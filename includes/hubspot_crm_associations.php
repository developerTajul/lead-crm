<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * HubSpot v3 API-তে রিকোয়েস্ট পাঠানোর ছোট হেল্পার।
 */
function leadcrm_hs_request(string $method, string $endpoint, ?array $body = null): array|\WP_Error
{
    $args = [
        'method'  => $method,
        'timeout' => 15,
        'headers' => [
            'Authorization' => 'Bearer ' . HUBSPOT_ACCESS_TOKEN,
            'Content-Type'  => 'application/json',
        ],
    ];

    if ($body !== null) {
        $args['body'] = wp_json_encode($body);
    }

    $response = wp_remote_request('https://api.hubapi.com' . $endpoint, $args);
    if (is_wp_error($response)) {
        return $response;
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $raw    = (string) wp_remote_retrieve_body($response);

    if ($status < 200 || $status >= 300) {
        return new \WP_Error('hubspot_api_error', "HTTP {$status}: {$raw}");
    }

    return (array) json_decode($raw, true);
}

/**
 * দুটি HubSpot অবজেক্ট যুক্ত করা (যেমন: deal_to_contact, contact_to_company)।
 */
function leadcrm_hs_link(string $from_type, string $from_id, string $to_type, string $to_id, string $type): bool|\WP_Error
{
    $endpoint = "/crm/v3/objects/{$from_type}/{$from_id}/associations/{$to_type}/{$to_id}/{$type}";
    $res      = leadcrm_hs_request('PUT', $endpoint);

    return is_wp_error($res) ? $res : true;
}

/**
 * কর্পোরেট ডোমেইন দিয়ে Company খোঁজা বা তৈরি করা (ফ্রি ইমেইল বাদ দিয়ে)।
 */
function leadcrm_hs_find_or_create_company(string $email, ?string $company_name): string|\WP_Error|null
{
    $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
    $free   = ['gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'icloud.com'];

    if ($domain === '' || in_array($domain, $free, true)) {
        return null;
    }

    // ১. ডোমেইন দিয়ে সার্চ
    $search = leadcrm_hs_request('POST', '/crm/v3/objects/companies/search', [
        'filterGroups' => [[
            'filters' => [['propertyName' => 'domain', 'operator' => 'EQ', 'value' => $domain]],
        ]],
        'limit' => 1,
    ]);

    if (is_wp_error($search)) {
        return $search;
    }

    if (! empty($search['results'][0]['id'])) {
        return (string) $search['results'][0]['id'];
    }

    // ২. না পেলে নতুন কোম্পানি তৈরি
    $created = leadcrm_hs_request('POST', '/crm/v3/objects/companies', [
        'properties' => [
            'name'   => $company_name ?: $domain,
            'domain' => $domain,
        ],
    ]);

    return is_wp_error($created) ? $created : (string) ($created['id'] ?? '');
}

/**
 * শুধুমাত্র Contact Form 7 লিডের জন্য Company ও Deal তৈরি করে Contact-এর সাথে যুক্ত করা।
 */

function leadcrm_sync_cf7_associations(array $lead, string $contact_id, int $lead_id = 0): bool|\WP_Error
{
    global $wpdb;

    // গার্ড ক্লজ: শুধু 'contact-form-7' হলেই নিচের কোড চলবে
    if (($lead['source'] ?? '') !== 'contact-form-7') {
        return true;
    }

    // ১. কর্পোরেট ইমেইল থাকলে Company খুঁজুন/তৈরি করুন এবং Contact-এর সাথে লিংক করুন
    $company_id = null;
    if (! empty($lead['email'])) {
        $company_res = leadcrm_hs_find_or_create_company((string) $lead['email'], $lead['company_name'] ?? null);
        if (is_wp_error($company_res)) {
            return $company_res;
        }
        $company_id = $company_res;

        if ($company_id) {
            leadcrm_hs_link('contacts', $contact_id, 'companies', $company_id, 'contact_to_company');
        }
    }

    // ২. নতুন Deal তৈরি করুন
    $deal_name = ($lead['name'] ?? $lead['email'] ?? 'Website Lead') . ' - CF7 Inquiry';
    $deal_res  = leadcrm_hs_request('POST', '/crm/v3/objects/deals', [
        'properties' => [
            'dealname'  => $deal_name,
            'pipeline'  => 'default',
            'dealstage' => 'appointmentscheduled',
        ],
    ]);

    if (is_wp_error($deal_res)) {
        return $deal_res;
    }

    $deal_id = (string) ($deal_res['id'] ?? '');

    // নতুন যোগ করা অংশ: ইনবাউন্ড ওয়েবহুক চেনার জন্য Deal ID ম্যাপ করে রাখা
    if ($lead_id > 0 && $deal_id !== '') {
        $wpdb->replace(
            $wpdb->prefix . 'crm_mappings',
            [
                'local_entity_id' => $lead_id,
                'provider'        => 'hubspot_deal',
                'crm_record_id'   => $deal_id,
                'last_synced_at'  => gmdate('Y-m-d H:i:s'),
            ]
        );
    }



    // ৩. Deal-কে Contact এবং Company-র সাথে লিংক করুন
    leadcrm_hs_link('deals', $deal_id, 'contacts', $contact_id, 'deal_to_contact');

    if ($company_id) {
        leadcrm_hs_link('deals', $deal_id, 'companies', $company_id, 'deal_to_company');
    }

    return true;
}