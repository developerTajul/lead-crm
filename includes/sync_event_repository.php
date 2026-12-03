<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Find an existing sync event ID by idempotency key. */
function leadcrm_find_sync_event_id(string $key): ?int
{
    global $wpdb;

    $table = $wpdb->prefix . 'sync_events';
    $id    = $wpdb->get_var(
        $wpdb->prepare("SELECT id FROM {$table} WHERE idempotency_key = %s LIMIT 1", $key)
    );

    return $id ? (int) $id : null;
}

/** Enqueue a provider-agnostic outbound sync event into the outbox table. */
function leadcrm_step4_enqueue_sync_event(int $lead_id, string $lead_uuid, array $normalized_lead, string $provider = 'hubspot'): ?int
{
    global $wpdb;

    $payload = wp_json_encode([
        'lead_id'   => $lead_id,
        'lead_uuid' => $lead_uuid,
        'lead'      => $normalized_lead,
    ]);

    if (! $payload) {
        return null;
    }

    $key         = sprintf('outbound:%s:lead.created:%d:%s', $provider, $lead_id, hash('sha256', $payload));
    $existing_id = leadcrm_find_sync_event_id($key);

    if ($existing_id) {
        return $existing_id;
    }

    $wpdb->insert(
        $wpdb->prefix . 'sync_events',
        [
            'idempotency_key' => $key,
            'provider'        => $provider,
            'event_type'      => 'lead.created',
            'payload_json'    => $payload,
            'status'          => 'pending',
            'attempts'        => 0,
            'created_at'      => gmdate('Y-m-d H:i:s'),
        ]
    );

    if ($wpdb->insert_id) {
        return (int) $wpdb->insert_id;
    }

    return leadcrm_find_sync_event_id($key);
}