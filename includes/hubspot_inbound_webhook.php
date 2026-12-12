<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', 'leadcrm_register_hubspot_webhook_route');

/** Register public REST API endpoint for HubSpot inbound webhooks. */
function leadcrm_register_hubspot_webhook_route(): void
{
    register_rest_route('lead-crm/v1', '/webhooks/hubspot', [
        'methods'             => 'POST',
        'callback'            => 'leadcrm_handle_hubspot_webhook',
        'permission_callback' => 'leadcrm_verify_hubspot_signature',
    ]);
}

/** Verify X-HubSpot-Signature-v3 (HMAC SHA-256) and reject stale requests (> 5 mins). */
function leadcrm_verify_hubspot_signature(\WP_REST_Request $request): bool|\WP_Error
{
    if (! defined('HUBSPOT_CLIENT_SECRET') || ! HUBSPOT_CLIENT_SECRET) {
        return new \WP_Error('missing_secret', 'HUBSPOT_CLIENT_SECRET is not configured.', ['status' => 500]);
    }

    $signature = (string) $request->get_header('x-hubspot-signature-v3');
    $timestamp = (string) $request->get_header('x-hubspot-request-timestamp');

    if ($signature === '' || $timestamp === '' || ! ctype_digit($timestamp)) {
        return new \WP_Error('invalid_headers', 'Missing or invalid HubSpot signature headers.', ['status' => 401]);
    }

    // Reject requests older than 5 minutes (300,000 ms) to prevent replay attacks.
    $age_ms = abs((int) round(microtime(true) * 1000) - (int) $timestamp);
    if ($age_ms > 300000) {
        return new \WP_Error('expired_request', 'Webhook timestamp expired.', ['status' => 401]);
    }

    $url    = rest_url('lead-crm/v1/webhooks/hubspot');
    $source = $request->get_method() . $url . $request->get_body() . $timestamp;
    $hash   = base64_encode(hash_hmac('sha256', $source, HUBSPOT_CLIENT_SECRET, true));

    if (! hash_equals($hash, $signature)) {
        return new \WP_Error('invalid_signature', 'HubSpot signature mismatch.', ['status' => 401]);
    }

    return true;
}

/** Receive verified HubSpot webhook events, enqueue to inbox, and return 200 OK fast. */
function leadcrm_handle_hubspot_webhook(\WP_REST_Request $request): \WP_REST_Response
{
    $events = json_decode($request->get_body(), true);
    if (! is_array($events)) {
        return new \WP_REST_Response(['status' => 'ignored'], 200);
    }

    $queued = 0;
    foreach ($events as $event) {
        if (! is_array($event) || empty($event['objectId']) || empty($event['subscriptionType'])) {
            continue;
        }

        if (leadcrm_enqueue_inbound_event($event)) {
            $queued++;
        }
    }

    if ($queued > 0) {
        leadcrm_step4b_dispatch_worker();
    }

    return new \WP_REST_Response(['received' => $queued], 200);
}

/** Store an idempotent inbound webhook event inside wp_sync_events. */
function leadcrm_enqueue_inbound_event(array $event): ?int
{
    global $wpdb;

    $event_uid = (string) ($event['eventId'] ?? hash('sha256', (string) wp_json_encode($event)));
    $key       = sprintf('inbound:hubspot:%s:%s', sanitize_key((string) $event['subscriptionType']), $event_uid);

    $existing_id = leadcrm_find_sync_event_id($key);
    if ($existing_id) {
        return $existing_id;
    }

    $payload = wp_json_encode($event);
    if (! $payload) {
        return null;
    }

    $wpdb->insert(
        $wpdb->prefix . 'sync_events',
        [
            'idempotency_key' => $key,
            'provider'        => 'hubspot',
            'event_type'      => 'inbound.' . sanitize_text_field((string) $event['subscriptionType']),
            'payload_json'    => $payload,
            'status'          => 'pending',
            'attempts'        => 0,
            'created_at'      => gmdate('Y-m-d H:i:s'),
        ]
    );

    return $wpdb->insert_id ? (int) $wpdb->insert_id : leadcrm_find_sync_event_id($key);
}

/** Apply inbound HubSpot contact property changes locally without re-triggering outbound sync. */
function leadcrm_process_inbound_hubspot_event(array $payload): bool|\WP_Error
{
    global $wpdb;

    $remote_id = (string) ($payload['objectId'] ?? '');
    if ($remote_id === '') {
        return new \WP_Error('missing_object_id', 'Missing HubSpot objectId.');
    }

    $sub_type  = (string) ($payload['subscriptionType'] ?? '');
    $prop      = (string) ($payload['propertyName'] ?? '');
    $value     = isset($payload['propertyValue']) && is_scalar($payload['propertyValue']) ? trim((string) $payload['propertyValue']) : '';
    $map_table = $wpdb->prefix . 'crm_mappings';

    // ১. Deal Stage ও Amount আপডেট হ্যান্ডেল করা (HubSpot Deal -> Local wp_leads)
    if ($sub_type === 'deal.propertyChange') {
        $lead_id = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT local_entity_id FROM {$map_table} WHERE provider = 'hubspot_deal' AND crm_record_id = %s LIMIT 1", $remote_id)
        );

        if ($lead_id <= 0) {
            return true;
        }

        // ক) Deal Stage বদলে 'closedwon' বা 'closedlost' হলে লোকাল wp_leads.status আপডেট হয়ে ডাইনামিকভাবে HubSpot Contact-এ সিঙ্ক হবে
        if ($prop === 'dealstage' && in_array(strtolower($value), ['closedwon', 'closedlost'], true)) {
            $new_status = strtolower($value) === 'closedwon' ? 'won' : 'lost';

            $wpdb->update(
                $wpdb->prefix . 'leads',
                [
                    'status'     => $new_status,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ],
                ['id' => $lead_id]
            );

            leadcrm_sync_contact_status_to_hubspot($lead_id, $new_status);
            return true;
        }

        // খ) Deal Amount বসানো বা পরিবর্তন হলে তা meta_json-এ 'deal_amount' হিসেবে সেভ হবে
        if ($prop === 'amount' && is_numeric($value)) {
            $existing_meta = $wpdb->get_var(
                $wpdb->prepare("SELECT meta_json FROM {$wpdb->prefix}leads WHERE id = %d LIMIT 1", $lead_id)
            );

            $merged_meta = leadcrm_merge_meta_json(
                is_string($existing_meta) ? $existing_meta : null,
                ['deal_amount' => (float) $value]
            );

            $wpdb->update(
                $wpdb->prefix . 'leads',
                [
                    'meta_json'  => $merged_meta,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ],
                ['id' => $lead_id]
            );
            return true;
        }

        return true;
    }

    $lead_id   = (int) $wpdb->get_var(
        $wpdb->prepare("SELECT local_entity_id FROM {$map_table} WHERE provider = 'hubspot' AND crm_record_id = %s LIMIT 1", $remote_id)
    );

    if (! $lead_id) {
        return true; // Contact not tracked locally yet; safely acknowledge.
    }

    $prop  = (string) ($payload['propertyName'] ?? '');
    $value = isset($payload['propertyValue']) && is_scalar($payload['propertyValue']) ? trim((string) $payload['propertyValue']) : '';

    $field_map = [
        'email'       => 'email',
        'phone'       => 'phone',
        'company'     => 'company_name',
        'website_url' => 'website_url',
    ];

    $updates = ['updated_at' => gmdate('Y-m-d H:i:s')];

    if (isset($field_map[$prop])) {
        $column = $field_map[$prop];
        if (in_array($column, ['email', 'phone'], true)) {
            $resolved = leadcrm_resolve_unique_contact($column, null, $value !== '' ? $value : null, $lead_id);
            if ($resolved === null && $value !== '') {
                return true; // Skip update to avoid UNIQUE constraint collision.
            }
            $updates[$column] = $resolved;
        } else {
            $updates[$column] = $value !== '' ? sanitize_text_field($value) : null;
        }
    } elseif (in_array($prop, ['firstname', 'lastname'], true)) {
        $existing_name = (string) $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}leads WHERE id = %d LIMIT 1", $lead_id));
        $parts         = array_values(array_filter(explode(' ', $existing_name)));
        $last          = count($parts) > 1 ? array_pop($parts) : '';
        $first         = implode(' ', $parts);

        $first = $prop === 'firstname' ? sanitize_text_field($value) : $first;
        $last  = $prop === 'lastname' ? sanitize_text_field($value) : $last;

        $updates['name'] = trim($first . ' ' . $last) ?: null;
    } else {
        return true; // Unmapped property change; ignore safely.
    }

    $wpdb->update($wpdb->prefix . 'leads', $updates, ['id' => $lead_id]);

    return true;
}

/** Map local wp_leads.status values dynamically to HubSpot hs_lead_status internal values. */
function leadcrm_map_status_to_hubspot(string $local_status): string
{
    $normalized = strtolower(trim($local_status));

    $map = [
        'new'       => 'NEW',
        'open'      => 'IN_PROGRESS',
        'contacted' => 'IN_PROGRESS',
        'qualified' => 'OPEN_DEAL',
        'won'       => 'WON',
        'lost'      => 'UNQUALIFIED',
    ];

    return $map[$normalized] ?? strtoupper($normalized);
}

/** Dynamically sync a lead's current wp_leads.status to the linked HubSpot Contact. */
function leadcrm_sync_contact_status_to_hubspot(int $lead_id, ?string $status = null): bool
{
    global $wpdb;

    if ($lead_id <= 0 || ! function_exists('leadcrm_hs_request')) {
        return false;
    }

    if ($status === null) {
        $status = (string) $wpdb->get_var(
            $wpdb->prepare("SELECT status FROM {$wpdb->prefix}leads WHERE id = %d LIMIT 1", $lead_id)
        );
    }

    if ($status === '') {
        return false;
    }

    $map_table         = $wpdb->prefix . 'crm_mappings';
    $contact_remote_id = (string) $wpdb->get_var(
        $wpdb->prepare("SELECT crm_record_id FROM {$map_table} WHERE provider = 'hubspot' AND local_entity_id = %d LIMIT 1", $lead_id)
    );

    if ($contact_remote_id === '') {
        return false;
    }

    $response = leadcrm_hs_request('PATCH', '/crm/v3/objects/contacts/' . rawurlencode($contact_remote_id), [
        'properties' => [
            'hs_lead_status' => leadcrm_map_status_to_hubspot($status),
        ],
    ]);

    return ! is_wp_error($response);
}