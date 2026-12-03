<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', 'leadcrm_register_meta_webhook_routes');

/**
 * Register REST API endpoints for Meta (Facebook Lead Ads & WhatsApp Business) webhooks.
 * Endpoint: /wp-json/lead-crm/v1/webhooks/meta
 */
function leadcrm_register_meta_webhook_routes(): void
{
    register_rest_route('lead-crm/v1', '/webhooks/meta', [
        [
            'methods'             => 'GET',
            'callback'            => 'leadcrm_verify_meta_webhook_challenge',
            'permission_callback' => '__return_true',
        ],
        [
            'methods'             => 'POST',
            'callback'            => 'leadcrm_handle_meta_webhook',
            'permission_callback' => 'leadcrm_verify_meta_signature',
        ],
    ]);
}

/**
 * Handle Meta Webhook Verification Challenge (GET request).
 * Meta sends hub.mode=subscribe, hub.verify_token, and hub.challenge.
 */
function leadcrm_verify_meta_webhook_challenge(\WP_REST_Request $request): \WP_REST_Response
{
    $mode         = (string) $request->get_param('hub_mode');
    $verify_token = (string) $request->get_param('hub_verify_token');
    $challenge    = (string) $request->get_param('hub_challenge');

    // Note: PHP converts dots in query params (hub.mode) to underscores (hub_mode)
    if ($mode === '') {
        $mode         = isset($_GET['hub_mode']) ? sanitize_text_field(wp_unslash((string) $_GET['hub_mode'])) : '';
        $verify_token = isset($_GET['hub_verify_token']) ? sanitize_text_field(wp_unslash((string) $_GET['hub_verify_token'])) : '';
        $challenge    = isset($_GET['hub_challenge']) ? sanitize_text_field(wp_unslash((string) $_GET['hub_challenge'])) : '';
    }

    $expected_token = defined('LEADCRM_META_VERIFY_TOKEN') ? (string) LEADCRM_META_VERIFY_TOKEN : '';

    if ($mode === 'subscribe' && $expected_token !== '' && hash_equals($expected_token, $verify_token)) {
        // Meta expects raw plain-text challenge string with HTTP 200
        header('Content-Type: text/plain; charset=utf-8');
        status_header(200);
        echo esc_html($challenge);
        exit;
    }

    return new \WP_REST_Response(['status' => 'forbidden'], 403);
}

/**
 * Verify X-Hub-Signature-256 header sent by Meta on every POST webhook event.
 */
function leadcrm_verify_meta_signature(\WP_REST_Request $request): bool|\WP_Error
{
    if (! defined('LEADCRM_META_APP_SECRET') || ! LEADCRM_META_APP_SECRET) {
        return true; // Skip strict check if secret is not configured in local dev
    }

    $signature = (string) $request->get_header('x-hub-signature-256');
    $expected  = 'sha256=' . hash_hmac('sha256', $request->get_body(), (string) LEADCRM_META_APP_SECRET);

    if ($signature === '' || ! hash_equals($expected, $signature)) {
        return new \WP_Error('invalid_meta_signature', 'Invalid X-Hub-Signature-256 header.', ['status' => 401]);
    }

    return true;
}

/**
 * Process incoming Facebook Lead Ads & WhatsApp Business webhook events.
 */
function leadcrm_handle_meta_webhook(\WP_REST_Request $request): \WP_REST_Response
{
    $body = json_decode($request->get_body(), true);

    if (! is_array($body) || empty($body['object']) || empty($body['entry']) || ! is_array($body['entry'])) {
        return new \WP_REST_Response(['status' => 'ignored_invalid_payload'], 200);
    }

    $object   = sanitize_key((string) $body['object']);
    $captured = 0;

    foreach ($body['entry'] as $entry) {
        if (! is_array($entry) || empty($entry['changes']) || ! is_array($entry['changes'])) {
            continue;
        }

        foreach ($entry['changes'] as $change) {
            if (! is_array($change) || empty($change['value']) || ! is_array($change['value'])) {
                continue;
            }

            $field = isset($change['field']) ? sanitize_key((string) $change['field']) : '';
            $value = $change['value'];

            // 1. Facebook Lead Ads Event (object = 'page', field = 'leadgen')
            if ($object === 'page' && $field === 'leadgen') {
                if (leadcrm_process_facebook_leadgen_event($value)) {
                    $captured++;
                }
            }

            // 2. WhatsApp Business Cloud API Event (object = 'whatsapp_business_account', field = 'messages')
            if ($object === 'whatsapp_business_account' && $field === 'messages') {
                $captured += leadcrm_process_whatsapp_message_event($value);
            }
        }
    }

    return new \WP_REST_Response([
        'status'         => 'processed',
        'leads_captured' => $captured,
    ], 200);
}

/**
 * Fetch lead fields from Meta Graph API using leadgen_id and persist to Lead CRM.
 */
function leadcrm_process_facebook_leadgen_event(array $value): bool
{
    $leadgen_id = isset($value['leadgen_id']) && is_scalar($value['leadgen_id']) ? sanitize_text_field((string) $value['leadgen_id']) : '';
    $form_id    = isset($value['form_id']) && is_scalar($value['form_id']) ? sanitize_text_field((string) $value['form_id']) : '';
    $page_id    = isset($value['page_id']) && is_scalar($value['page_id']) ? sanitize_text_field((string) $value['page_id']) : '';
    $ad_id      = isset($value['ad_id']) && is_scalar($value['ad_id']) ? sanitize_text_field((string) $value['ad_id']) : '';

    if ($leadgen_id === '') {
        return false;
    }

    // Allow local test mock injection without hitting live Meta Graph API
    $graph_data = apply_filters('leadcrm_meta_leadgen_data', null, $leadgen_id, $value);

    if (! is_array($graph_data)) {
        $access_token = defined('LEADCRM_META_PAGE_ACCESS_TOKEN') ? (string) LEADCRM_META_PAGE_ACCESS_TOKEN : '';
        if ($access_token === '') {
            error_log('[LeadCRM Meta] Missing LEADCRM_META_PAGE_ACCESS_TOKEN for leadgen_id: ' . $leadgen_id);
            return false;
        }

        $url      = sprintf('https://graph.facebook.com/v21.0/%s?fields=field_data,created_time,ad_name,campaign_name&access_token=%s', rawurlencode($leadgen_id), rawurlencode($access_token));
        $response = wp_remote_get($url, ['timeout' => 15]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            error_log('[LeadCRM Meta] Failed Graph API lookup for leadgen_id: ' . $leadgen_id);
            return false;
        }

        $graph_data = json_decode(wp_remote_retrieve_body($response), true);
    }

    if (! is_array($graph_data) || empty($graph_data['field_data']) || ! is_array($graph_data['field_data'])) {
        return false;
    }

    $fields = [];
    foreach ($graph_data['field_data'] as $item) {
        if (! is_array($item) || empty($item['name']) || empty($item['values'][0])) {
            continue;
        }
        $key          = sanitize_key((string) $item['name']);
        $fields[$key] = sanitize_text_field((string) $item['values'][0]);
    }

    $full_name = $fields['full_name']
        ?? trim(($fields['first_name'] ?? '') . ' ' . ($fields['last_name'] ?? ''));

    $lead = [
        'name'         => $full_name !== '' ? $full_name : null,
        'email'        => isset($fields['email']) ? sanitize_email($fields['email']) : null,
        'phone'        => $fields['phone_number'] ?? $fields['phone'] ?? null,
        'company_name' => $fields['company_name'] ?? null,
        'website_url'  => isset($fields['website']) ? esc_url_raw($fields['website']) : null,
        'status'       => 'new',
        'source'       => 'facebook_lead_ads',
        'meta'         => [
            'leadgen_id'    => $leadgen_id,
            'form_id'       => $form_id,
            'page_id'       => $page_id,
            'ad_id'         => $ad_id,
            'ad_name'       => isset($graph_data['ad_name']) ? sanitize_text_field((string) $graph_data['ad_name']) : null,
            'campaign_name' => isset($graph_data['campaign_name']) ? sanitize_text_field((string) $graph_data['campaign_name']) : null,
        ],
    ];

    $normalized = leadcrm_normalize_lead($lead);
    if ($normalized === null) {
        return false;
    }

    leadcrm_capture_lead($normalized);
    return true;
}

/**
 * Extract inbound WhatsApp Business lead details and persist to Lead CRM.
 */
function leadcrm_process_whatsapp_message_event(array $value): int
{
    if (empty($value['messages']) || ! is_array($value['messages'])) {
        return 0; // Status updates (sent/delivered/read) do not have 'messages'
    }

    $contacts_map = [];
    if (! empty($value['contacts']) && is_array($value['contacts'])) {
        foreach ($value['contacts'] as $contact) {
            if (! is_array($contact) || empty($contact['wa_id'])) {
                continue;
            }
            $wa_id                = sanitize_text_field((string) $contact['wa_id']);
            $profile_name         = isset($contact['profile']['name']) ? sanitize_text_field((string) $contact['profile']['name']) : '';
            $contacts_map[$wa_id] = $profile_name;
        }
    }

    $count = 0;

    foreach ($value['messages'] as $msg) {
        if (! is_array($msg) || empty($msg['from'])) {
            continue;
        }

        $from_digits = preg_replace('/\D+/', '', (string) $msg['from']);
        if ($from_digits === '') {
            continue;
        }

        $phone        = '+' . $from_digits;
        $sender_name  = $contacts_map[$from_digits] ?? ('WhatsApp User ' . substr($from_digits, -4));
        $message_body = isset($msg['text']['body']) ? sanitize_textarea_field((string) $msg['text']['body']) : '';
        $referral     = isset($msg['referral']) && is_array($msg['referral']) ? $msg['referral'] : [];

        // Extract email if the visitor typed an email inside their WhatsApp message
        $extracted_email = null;
        if ($message_body !== '' && preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $message_body, $matches)) {
            $extracted_email = sanitize_email($matches[0]);
        }

        $lead = [
            'name'         => $sender_name,
            'email'        => $extracted_email,
            'phone'        => $phone,
            'company_name' => null,
            'website_url'  => null,
            'status'       => 'new',
            'source'       => ! empty($referral) ? 'whatsapp_ads' : 'whatsapp_inbound',
            'meta'         => [
                'wa_message_id' => isset($msg['id']) ? sanitize_text_field((string) $msg['id']) : null,
                'message'       => $message_body,
                'ad_source_id'  => isset($referral['source_id']) ? sanitize_text_field((string) $referral['source_id']) : null,
                'ad_headline'   => isset($referral['headline']) ? sanitize_text_field((string) $referral['headline']) : null,
            ],
        ];

        $normalized = leadcrm_normalize_lead($lead);
        if ($normalized === null) {
            continue;
        }

        leadcrm_capture_lead($normalized);
        $count++;
    }

    return $count;
}