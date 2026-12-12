<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_action(LEADCRM_DRAIN_HOOK, 'leadcrm_step4b_drain_queue');

/** 1. Trigger: Wake up background worker immediately (non-blocking). */
function leadcrm_step4b_dispatch_worker(): void
{
    if (! wp_next_scheduled(LEADCRM_DRAIN_HOOK)) {
        wp_schedule_single_event(time(), LEADCRM_DRAIN_HOOK);
    }

    spawn_cron();
}

/** 2. Queue Runner: Fetch pending outbox events and pass to processor. */
function leadcrm_step4b_drain_queue(): void
{
    global $wpdb;

    $events = (array) $wpdb->get_results(
        "SELECT * FROM {$wpdb->prefix}sync_events WHERE status = 'pending' ORDER BY id ASC LIMIT 10",
        ARRAY_A
    );

    foreach ($events as $event) {
        leadcrm_step4b_process_event($event);
    }
}


/** 3. Event Processor: Claim event, route outbound/inbound, and update status. */
function leadcrm_step4b_process_event(array $event): void
{
    global $wpdb;

    $table    = $wpdb->prefix . 'sync_events';
    $event_id = (int) $event['id'];

    $claimed = $wpdb->update($table, ['status' => 'processing'], ['id' => $event_id, 'status' => 'pending']);
    if ($claimed !== 1) {
        return;
    }

    $payload = json_decode((string) $event['payload_json'], true);
    if (! is_array($payload)) {
        $wpdb->update($table, ['status' => 'failed', 'last_error' => 'Invalid JSON payload'], ['id' => $event_id]);
        return;
    }

    // Route 1: Inbound webhook event from HubSpot (Never re-enqueues outbound)
    if (str_starts_with((string) ($event['event_type'] ?? ''), 'inbound.')) {
        $result = leadcrm_process_inbound_hubspot_event($payload);
    } else {
        // Route 2: Outbound lead sync to HubSpot
        if (empty($payload['lead']) || empty($payload['lead_uuid'])) {
            $wpdb->update($table, ['status' => 'failed', 'last_error' => 'Invalid outbox payload'], ['id' => $event_id]);
            return;
        }

        $props  = leadcrm_map_to_hubspot_properties($payload['lead'], (string) $payload['lead_uuid']);
        $result = leadcrm_step4b_sync_hubspot_contact((int) $payload['lead_id'], $props);

        // নতুন যোগ করা অংশ: Contact তৈরি সফল হলে এবং source 'contact-form-7' হলে Association তৈরি হবে
        if (! is_wp_error($result)) {
            $result = leadcrm_sync_cf7_associations($payload['lead'], $result, (int) $payload['lead_id']);
        }
    }

    if (is_wp_error($result)) {
        $wpdb->update($table, ['status' => 'failed', 'last_error' => $result->get_error_message()], ['id' => $event_id]);
        return;
    }

    $wpdb->update($table, ['status' => 'completed', 'processed_at' => gmdate('Y-m-d H:i:s'), 'last_error' => null], ['id' => $event_id]);
}

/** 4. External Adapter: Create or update contact in HubSpot with Graceful Degradation. */
function leadcrm_step4b_sync_hubspot_contact(int $lead_id, array $properties): string|\WP_Error
{
    global $wpdb;

    if (! defined('HUBSPOT_ACCESS_TOKEN') || ! HUBSPOT_ACCESS_TOKEN) {
        return new \WP_Error('missing_token', 'HUBSPOT_ACCESS_TOKEN is not configured.');
    }

    $map_table = $wpdb->prefix . 'crm_mappings';
    $mapping   = $wpdb->get_row(
        $wpdb->prepare("SELECT id, crm_record_id FROM {$map_table} WHERE local_entity_id = %d AND provider = 'hubspot' LIMIT 1", $lead_id),
        ARRAY_A
    );

    $remote_id = $mapping['crm_record_id'] ?? null;
    $url       = 'https://api.hubapi.com/crm/v3/objects/contacts' . ($remote_id ? '/' . rawurlencode($remote_id) : '');
    $method    = $remote_id ? 'PATCH' : 'POST';

    if (! $remote_id && empty($properties['hs_lead_status'])) {
        $properties['hs_lead_status'] = 'NEW';
    }

    $send_request = static function (array $props) use ($url, $method) {
        return wp_remote_request($url, [
            'method'  => $method,
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . HUBSPOT_ACCESS_TOKEN,
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode(['properties' => $props]),
        ]);
    };

    $response = $send_request($properties);
    if (is_wp_error($response)) {
        return $response;
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $raw    = (string) wp_remote_retrieve_body($response);
    $body   = (array) json_decode($raw, true);

    // Graceful Degradation: কোনো কাস্টম/অপশনাল প্রপার্টি পোর্টালে না থাকলে সেটি বাদ দিয়ে একবার রিট্রাই করুন
    if ($status === 400 && ! empty($body['errors']) && is_array($body['errors'])) {
        $stripped = false;
        foreach ($body['errors'] as $err) {
            if (($err['code'] ?? '') === 'PROPERTY_DOESNT_EXIST' && ! empty($err['context']['propertyName'][0])) {
                $missing_prop = (string) $err['context']['propertyName'][0];
                if (isset($properties[$missing_prop])) {
                    unset($properties[$missing_prop]);
                    $stripped = true;
                }
            }
        }

        if ($stripped && ! empty($properties)) {
            $response = $send_request($properties);
            if (is_wp_error($response)) {
                return $response;
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $raw    = (string) wp_remote_retrieve_body($response);
            $body   = (array) json_decode($raw, true);
        }
    }

    $new_id = (string) ($body['id'] ?? '');

    if ($status < 200 || $status >= 300 || ! $new_id) {
        return new \WP_Error('hubspot_api_error', "HTTP {$status}: {$raw}");
    }

    if ($mapping) {
        $wpdb->update($map_table, ['crm_record_id' => $new_id, 'last_synced_at' => gmdate('Y-m-d H:i:s')], ['id' => (int) $mapping['id']]);
        return $new_id;
    }

    $wpdb->insert($map_table, [
        'local_entity_id' => $lead_id,
        'provider'        => 'hubspot',
        'crm_record_id'   => $new_id,
        'last_synced_at'  => gmdate('Y-m-d H:i:s'),
    ]);

    return $new_id;
}