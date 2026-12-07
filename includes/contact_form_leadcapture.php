<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_action('wpcf7_before_send_mail', 'leadcrm_handle_cf7_submission');

function leadcrm_handle_cf7_submission(\WPCF7_ContactForm $contact_form): void
{
    $submission = \WPCF7_Submission::get_instance();
    if (! $submission instanceof \WPCF7_Submission) {
        return;
    }

    $data = (array) $submission->get_posted_data();

    // ১. Raw ডেটা বের করা এবং শুরু-শেষের স্পেস (trim) পরিষ্কার করা
    $raw_name         = isset($data['your_name']) && is_scalar($data['your_name']) ? trim((string) $data['your_name']) : '';
    $raw_email        = isset($data['email']) && is_scalar($data['email']) ? trim((string) $data['email']) : '';
    $raw_phone        = isset($data['phone']) && is_scalar($data['phone']) ? trim((string) $data['phone']) : '';
    $raw_company_name = isset($data['company_name']) && is_scalar($data['company_name']) ? trim((string) $data['company_name']) : '';
    $raw_website_url  = isset($data['website_url']) && is_scalar($data['website_url']) ? trim((string) $data['website_url']) : '';
    $raw_message      = isset($data['message']) && is_scalar($data['message']) ? trim((string) $data['message']) : '';

    // ২. ফিল্ড অনুযায়ী Sanitize করা (ফাঁকা হয়ে গেলে সরাসরি null)
    $name         = ($raw_name !== '' ? sanitize_text_field($raw_name) : '') ?: null;
    $email        = ($raw_email !== '' ? sanitize_email($raw_email) : '') ?: null;
    $phone        = ($raw_phone !== '' ? sanitize_text_field($raw_phone) : '') ?: null;
    $company_name = ($raw_company_name !== '' ? sanitize_text_field($raw_company_name) : '') ?: null;
    $website_url  = ($raw_website_url !== '' ? esc_url_raw($raw_website_url) : '') ?: null;
    $message      = ($raw_message !== '' ? sanitize_textarea_field($raw_message) : '') ?: null;
    $form_slug    = sanitize_key($contact_form->name()) ?: null;


    // ২.৫ অ্যাট্রিবিউশন ডাটা বের করা (হিডেন ফিল্ড অগ্রাধিকার পাবে, না থাকলে কুকি)
    $attribution = leadcrm_normalize_attribution_data($data['leadcrm_attribution'] ?? null)
        ?? leadcrm_get_attribution_from_cookie();

    $meta = [
        'form_name' => $form_slug,
        'message'   => $message,
    ];

    if ($attribution !== null) {
        $meta['attribution'] = $attribution;
    }

    // ৩. ডাটাবেস স্কিমা অনুযায়ী ফাইনাল অ্যারে তৈরি
    $lead = [
        'name'         => $name,
        'email'        => $email,
        'phone'        => $phone,
        'company_name' => $company_name,
        'website_url'  => $website_url,
        'status'       => 'new',
        'source'       => 'contact-form-7',
        'meta'         => $meta,
    ];

    $normalized = leadcrm_normalize_lead($lead);
    if ($normalized !== null) {
        leadcrm_capture_lead($normalized);
    }
}
