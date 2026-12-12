<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', 'leadcrm_register_export_leads_route');

/** Register secure REST API endpoint for incremental lead exports to BigQuery. */
function leadcrm_register_export_leads_route(): void
{
    register_rest_route('lead-crm/v1', '/export/leads', [
        'methods'             => 'GET',
        'callback'            => 'leadcrm_handle_export_leads',
        'permission_callback' => 'leadcrm_verify_export_token',
    ]);
}

/** Verify Bearer token against LEADCRM_EXPORT_SECRET using timing-safe comparison. */
function leadcrm_verify_export_token(\WP_REST_Request $request): bool|\WP_Error
{
    if (! defined('LEADCRM_EXPORT_SECRET') || ! LEADCRM_EXPORT_SECRET) {
        return new \WP_Error('missing_export_secret', 'LEADCRM_EXPORT_SECRET is not configured.', ['status' => 500]);
    }

    $auth_header = (string) $request->get_header('authorization');
    if (stripos($auth_header, 'Bearer ') !== 0) {
        return new \WP_Error('unauthorized', 'Missing Bearer authorization header.', ['status' => 401]);
    }

    $provided_token = trim(substr($auth_header, 7));
    if (! hash_equals((string) LEADCRM_EXPORT_SECRET, $provided_token)) {
        return new \WP_Error('invalid_token', 'Invalid export bearer token.', ['status' => 401]);
    }

    return true;
}

/** Return normalized leads updated after the composite cursor (updated_at, id). */
function leadcrm_handle_export_leads(\WP_REST_Request $request): \WP_REST_Response
{
    global $wpdb;

    $raw_since = sanitize_text_field((string) $request->get_param('updated_since'));
    $last_id   = max(0, (int) $request->get_param('last_id'));
    $limit     = (int) $request->get_param('limit');
    $limit     = $limit > 0 ? min($limit, 500) : 200;

    $timestamp = $raw_since !== '' ? strtotime($raw_since) : false;
    $since_utc = $timestamp !== false ? gmdate('Y-m-d H:i:s', $timestamp) : '1970-01-01 00:00:00';

    $table = $wpdb->prefix . 'leads';
    $sql   = $wpdb->prepare(
        "SELECT id, status, source, meta_json, created_at, updated_at
         FROM {$table}
         WHERE (updated_at > %s) OR (updated_at = %s AND id > %d)
         ORDER BY updated_at ASC, id ASC
         LIMIT %d",
        $since_utc,
        $since_utc,
        $last_id,
        $limit
    );

    $rows = $wpdb->get_results($sql, ARRAY_A) ?: [];
    $data = [];

    foreach ($rows as $row) {
        $meta        = is_string($row['meta_json']) ? json_decode($row['meta_json'], true) : [];
        $meta        = is_array($meta) ? $meta : [];
        $attribution = isset($meta['attribution']) && is_array($meta['attribution']) ? $meta['attribution'] : [];
        $first_touch = isset($attribution['first_touch']) && is_array($attribution['first_touch']) ? $attribution['first_touch'] : [];
        $last_touch  = isset($attribution['last_touch']) && is_array($attribution['last_touch']) ? $attribution['last_touch'] : [];

        // first_touch যদি 'direct' বা 'none' হয়, তবে last_touch থেকে আসল ক্যাম্পেইন সোর্স অগ্রাধিকার পাবে
        $first_src = isset($first_touch['utm_source']) && $first_touch['utm_source'] !== 'direct' ? $first_touch['utm_source'] : null;
        $first_med = isset($first_touch['utm_medium']) && $first_touch['utm_medium'] !== 'none' ? $first_touch['utm_medium'] : null;

        $resolved_source = $first_src ?? $last_touch['utm_source'] ?? $first_touch['utm_source'] ?? 'direct';
        $resolved_medium = $first_med ?? $last_touch['utm_medium'] ?? $first_touch['utm_medium'] ?? 'none';

        $created_ts = strtotime((string) $row['created_at'] . ' UTC');
        $updated_ts = strtotime((string) $row['updated_at'] . ' UTC');

        $data[] = [
            'lead_id'    => (int) $row['id'],
            'status'     => (string) ($row['status'] ?: 'new'),
            'source'     => (string) ($row['source'] ?: 'unknown'),
            'utm_source' => (string) $resolved_source,
            'utm_medium' => (string) $resolved_medium,
            'budget'     => isset($meta['deal_amount']) && is_numeric($meta['deal_amount']) ? (float) $meta['deal_amount'] : 0.0,
            'created_at' => $created_ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $created_ts) : gmdate('Y-m-d\TH:i:s\Z'),
            'updated_at' => $updated_ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $updated_ts) : gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    $last_item = end($data);
    $response  = new \WP_REST_Response([
        'leads'       => $data,
        'count'       => count($data),
        'has_more'    => count($data) === $limit,
        'next_cursor' => $last_item ? [
            'updated_since' => $last_item['updated_at'],
            'last_id'       => $last_item['lead_id'],
        ] : null,
    ], 200);

    // Prevent Pantheon edge CDN from caching incremental sync responses.
    $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    $response->header('Pragma', 'no-cache');

    return $response;
}