<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', 'leadcrm_register_chatbot_webhook_route');
add_action('ailgc_lead_captured', 'leadcrm_handle_local_chatbot_lead');

/** Register REST API endpoint to receive leads from AI Lead-Gen Chatbot. */
function leadcrm_register_chatbot_webhook_route(): void
{
    register_rest_route('lead-crm/v1', '/webhooks/chatbot', [
        'methods'             => 'POST',
        'callback'            => 'leadcrm_handle_chatbot_webhook',
        'permission_callback' => 'leadcrm_verify_chatbot_signature',
    ]);
}

/** Verify X-AILGC-Signature header (sha256=HMAC of raw JSON body). */
function leadcrm_verify_chatbot_signature(\WP_REST_Request $request): bool|\WP_Error
{
    if (! defined('LEADCRM_CHATBOT_SECRET') || ! LEADCRM_CHATBOT_SECRET) {
        return true;
    }

    $signature = (string) $request->get_header('x-ailgc-signature');
    $expected  = 'sha256=' . hash_hmac('sha256', $request->get_body(), (string) LEADCRM_CHATBOT_SECRET);

    if ($signature === '' || ! hash_equals($expected, $signature)) {
        return new \WP_Error('invalid_signature', 'Invalid chatbot webhook signature.', ['status' => 401]);
    }

    return true;
}

/** Map raw chatbot lead fields and persist to wp_leads + HubSpot outbox. */
function leadcrm_persist_chatbot_lead(array $data): ?int
{
    $raw_company = $data['company'] ?? $data['company_name'] ?? null;

    $attribution = leadcrm_normalize_attribution_data($data['attribution'] ?? null)
        ?? leadcrm_get_attribution_from_cookie();

    $meta = [
        'message' => isset($data['message']) && is_scalar($data['message']) ? sanitize_textarea_field((string) $data['message']) : null,
    ];

    if ($attribution !== null) {
        $meta['attribution'] = $attribution;
    }

    $lead = [
        'name'         => isset($data['name']) && is_scalar($data['name']) ? sanitize_text_field((string) $data['name']) : null,
        'email'        => isset($data['email']) && is_scalar($data['email']) ? sanitize_email((string) $data['email']) : null,
        'phone'        => isset($data['phone']) && is_scalar($data['phone']) ? sanitize_text_field((string) $data['phone']) : null,
        'company_name' => is_scalar($raw_company) ? sanitize_text_field((string) $raw_company) : null,
        'website_url'  => isset($data['website_url']) && is_scalar($data['website_url']) ? esc_url_raw((string) $data['website_url']) : null,
        'status'       => 'new',
        'source'       => 'ai_chatbot',
        'meta'         => $meta,
    ];

    $normalized = leadcrm_normalize_lead($lead);
    if ($normalized === null) {
        return null;
    }

    return leadcrm_capture_lead($normalized);
}


/** Normalize incoming chatbot webhook JSON payload and persist. */
function leadcrm_handle_chatbot_webhook(\WP_REST_Request $request): \WP_REST_Response
{
    $body = json_decode($request->get_body(), true);
    if (! is_array($body)) {
        return new \WP_REST_Response(['status' => 'invalid_json'], 400);
    }

    // Extract nested 'lead' payload sent by AI Lead-Gen Chatbot
    $data    = is_array($body['lead'] ?? null) ? $body['lead'] : $body;
    $lead_id = leadcrm_persist_chatbot_lead($data);

    if ($lead_id === null) {
        return new \WP_REST_Response(['status' => 'ignored_missing_contact'], 200);
    }

    return new \WP_REST_Response([
        'status'  => 'captured',
        'lead_id' => $lead_id,
    ], 200);
}

/** Direct same-site hook fallback when both plugins run on the same WordPress instance. */
function leadcrm_handle_local_chatbot_lead(array $lead): void
{
    leadcrm_persist_chatbot_lead($lead);
}