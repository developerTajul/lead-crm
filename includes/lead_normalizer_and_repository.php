<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Build a clean, database-ready lead structure (DTO array). */
function leadcrm_normalize_lead(array $lead): ?array
{
    $raw_email = trim((string) ($lead['email'] ?? ''));
    $email     = ($raw_email !== '' && is_email($raw_email)) ? strtolower($raw_email) : null;

    $raw_phone = trim((string) ($lead['phone'] ?? ''));
    $digits    = (string) preg_replace('/\D/', '', $raw_phone);
    $phone     = $digits === '' ? null : (str_starts_with($raw_phone, '+') ? '+' : '') . $digits;

    if ($email === null && $phone === null) {
        return null;
    }

    $meta = is_array($lead['meta'] ?? null) ? $lead['meta'] : [];
    $meta = array_filter($meta, static fn ($v): bool => $v !== '' && $v !== null);

    return [
        'name'         => trim((string) ($lead['name'] ?? '')) ?: null,
        'email'        => $email,
        'phone'        => $phone,
        'company_name' => trim((string) ($lead['company_name'] ?? '')) ?: null,
        'website_url'  => trim((string) ($lead['website_url'] ?? '')) ?: null,
        'status'       => trim((string) ($lead['status'] ?? '')) ?: 'new',
        'source'       => trim((string) ($lead['source'] ?? '')) ?: 'unknown',
        'meta'         => $meta,
    ];
}


/** Map normalized lead data to HubSpot Contact properties (Dual-Support: Custom + Native). */
function leadcrm_map_to_hubspot_properties(array $lead, string $lead_uuid): array
{
    $parts      = array_values(array_filter(explode(' ', $lead['name'] ?? '')));
    $last_name  = count($parts) > 1 ? array_pop($parts) : null;
    $first_name = $parts ? implode(' ', $parts) : null;

    $attr  = is_array($lead['meta']['attribution'] ?? null) ? $lead['meta']['attribution'] : [];
    $first = is_array($attr['first_touch'] ?? null) ? $attr['first_touch'] : [];
    $last  = is_array($attr['last_touch'] ?? null) ? $attr['last_touch'] : [];

    $first_source = isset($first['utm_source']) && $first['utm_source'] !== 'direct' ? $first['utm_source'] : null;
    $first_medium = isset($first['utm_medium']) && $first['utm_medium'] !== 'none' ? $first['utm_medium'] : null;

    $utm_source   = $first_source ?? ($last['utm_source'] ?? ($first['utm_source'] ?? null));
    $utm_medium   = $first_medium ?? ($last['utm_medium'] ?? ($first['utm_medium'] ?? null));
    $utm_campaign = $last['utm_campaign'] ?? ($first['utm_campaign'] ?? null);
    $gclid        = $last['gclid'] ?? ($first['gclid'] ?? null);
    $fbclid       = $last['fbclid'] ?? ($first['fbclid'] ?? null);

    $properties = [
        'firstname'              => $first_name,
        'lastname'               => $last_name,
        'email'                  => $lead['email'] ?? null,
        'phone'                  => $lead['phone'] ?? null,
        'company'                => $lead['company_name'] ?? null,
        'website_url'            => $lead['website_url'] ?? null,
        'lead_source'            => $lead['source'] ?? null,
        'message'                => $lead['meta']['message'] ?? null,
        'leadbridge_external_id' => $lead_uuid,

        // ১. কাস্টম অ্যাট্রিবিউশন প্রপার্টি (Free ও Paid সব HubSpot পোর্টালে কাজ করবে)
        'utm_source'             => $utm_source,
        'utm_medium'             => $utm_medium,
        'utm_campaign'           => $utm_campaign,
        'original_source'        => $utm_source,
        'latest_campaign'        => $utm_campaign,
        'gclid'                  => $gclid,
        'fbclid'                 => $fbclid,
    ];

    // ২. নেটিভ HubSpot সাপোর্ট (ক্লায়েন্ট সাইটে HubSpot Tracking Code থাকলে)
    if (function_exists('leadcrm_get_hubspot_utk')) {
        $utk = leadcrm_get_hubspot_utk();
        if ($utk !== null) {
            $properties['hubspot_utk'] = $utk;
        }
    }

    return array_filter($properties);
}

/** Merge existing JSON meta with incoming meta array while preserving first_touch attribution. */
function leadcrm_merge_meta_json(?string $existing_json, array $new_meta): ?string
{
    $decoded  = ($existing_json && is_string($existing_json)) ? json_decode($existing_json, true) : [];
    $existing = is_array($decoded) ? $decoded : [];

    // পুরনো লিডের সাথে নতুন ডাটা মার্জ হওয়ার সময় আগের first_touch সুরক্ষিত রাখা
    if (isset($existing['attribution']['first_touch']) && isset($new_meta['attribution'])) {
        $new_meta['attribution']['first_touch'] = $existing['attribution']['first_touch'];
    }

    $merged = array_merge($existing, $new_meta);

    return $merged ? (wp_json_encode($merged) ?: null) : null;
}

/** Resolve email or phone safely without colliding with another lead's UNIQUE constraint. */
function leadcrm_resolve_unique_contact(string $column, ?string $current, ?string $incoming, int $exclude_id): ?string
{
    global $wpdb;

    if ($current) {
        return $current;
    }

    if (! $incoming) {
        return null;
    }

    $table = $wpdb->prefix . 'leads';
    $owner = $wpdb->get_var(
        $wpdb->prepare("SELECT id FROM {$table} WHERE {$column} = %s AND id != %d LIMIT 1", $incoming, $exclude_id)
    );

    return $owner ? null : $incoming;
}

/**
 * Update an existing lead row safely without violating UNIQUE constraints.
 *
 * @return array{id: int, uuid: string}
 */
function leadcrm_update_lead(array $existing, array $lead): array
{
    global $wpdb;

    $lead_id = (int) $existing['id'];
    $source  = ($existing['source'] ?? '') === 'woocommerce_order' ? 'woocommerce_order' : $lead['source'];
    $status  = in_array($existing['status'] ?? '', ['converted', 'won'], true) ? $existing['status'] : $lead['status'];

    $wpdb->update(
        $wpdb->prefix . 'leads',
        [
            'name'         => $lead['name'] ?? ($existing['name'] ?: null),
            'email'        => leadcrm_resolve_unique_contact('email', $existing['email'] ?: null, $lead['email'], $lead_id),
            'phone'        => leadcrm_resolve_unique_contact('phone', $existing['phone'] ?: null, $lead['phone'], $lead_id),
            'company_name' => $lead['company_name'] ?? ($existing['company_name'] ?: null),
            'website_url'  => $lead['website_url'] ?? ($existing['website_url'] ?: null),
            'status'       => $status,
            'source'       => $source,
            'meta_json'    => leadcrm_merge_meta_json($existing['meta_json'] ?? null, $lead['meta']),
            'updated_at'   => gmdate('Y-m-d H:i:s'),
        ],
        ['id' => $lead_id]
    );

    return [
        'id'   => $lead_id,
        'uuid' => (string) $existing['uuid'],
    ];
}

/** Find an existing lead by email first, falling back to phone. */
function leadcrm_find_existing_lead(?string $email, ?string $phone): ?array
{
    global $wpdb;

    $table = $wpdb->prefix . 'leads';

    if ($email) {
        $lead = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE email = %s LIMIT 1", $email),
            ARRAY_A
        );
        if (is_array($lead)) {
            return $lead;
        }
    }

    if ($phone) {
        $lead = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE phone = %s LIMIT 1", $phone),
            ARRAY_A
        );
        if (is_array($lead)) {
            return $lead;
        }
    }

    return null;
}

/**
 * Insert a new lead row into the database.
 *
 * @return ?array{id: int, uuid: string}
 */
function leadcrm_insert_lead(array $normalized_lead): ?array
{
    global $wpdb;

    $now       = gmdate('Y-m-d H:i:s');
    $uuid      = wp_generate_uuid4();
    $meta_json = empty($normalized_lead['meta']) ? null : (wp_json_encode($normalized_lead['meta']) ?: null);

    $inserted = $wpdb->insert(
        $wpdb->prefix . 'leads',
        [
            'uuid'         => $uuid,
            'name'         => $normalized_lead['name'],
            'email'        => $normalized_lead['email'],
            'phone'        => $normalized_lead['phone'],
            'company_name' => $normalized_lead['company_name'],
            'website_url'  => $normalized_lead['website_url'],
            'status'       => $normalized_lead['status'],
            'source'       => $normalized_lead['source'],
            'meta_json'    => $meta_json,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]
    );

    if ($inserted === false || ! $wpdb->insert_id) {
        return null;
    }

    return [
        'id'   => (int) $wpdb->insert_id,
        'uuid' => $uuid,
    ];
}

/**
 * Insert a new lead or update an existing one.
 *
 * @return ?array{id: int, uuid: string}
 */
function leadcrm_step3_save_lead(array $normalized_lead): ?array
{
    $existing = leadcrm_find_existing_lead($normalized_lead['email'], $normalized_lead['phone']);

    if ($existing) {
        return leadcrm_update_lead($existing, $normalized_lead);
    }

    return leadcrm_insert_lead($normalized_lead);
}


/** Orchestrate lead persistence, generic outbox enqueuing, and worker dispatch. */
function leadcrm_capture_lead(array $normalized_lead): ?int
{
    $saved = leadcrm_step3_save_lead($normalized_lead);
    if (! $saved) {
        return null;
    }

    leadcrm_step4_enqueue_sync_event($saved['id'], $saved['uuid'], $normalized_lead);
    
    leadcrm_step4b_dispatch_worker();

    return $saved['id'];
}
