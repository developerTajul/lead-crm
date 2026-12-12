<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * একটি সিঙ্গেল টাচপয়েন্ট (first_touch বা last_touch) এর ফিল্ডগুলো স্যানিটাইজ করা।
 */
function leadcrm_sanitize_attribution_touch(mixed $touch): ?array
{
    if (! is_array($touch)) {
        return null;
    }

    $clean = [];

    $text_keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'timestamp'];
    foreach ($text_keys as $key) {
        if (isset($touch[$key]) && is_scalar($touch[$key])) {
            $val = trim(sanitize_text_field((string) $touch[$key]));
            if ($val !== '') {
                $clean[$key] = $val;
            }
        }
    }

    if (isset($touch['landing_page']) && is_scalar($touch['landing_page'])) {
        $url = trim(esc_url_raw((string) $touch['landing_page']));
        if ($url !== '') {
            $clean['landing_page'] = $url;
        }
    }

    return $clean !== [] ? $clean : null;
}

/**
 * র-অ্যাট্রিবিউশন ডাটা (JSON স্ট্রিং বা অ্যারে) ডিকোড ও নর্মালাইজ করা।
 */
function leadcrm_normalize_attribution_data(mixed $raw): ?array
{
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode(wp_unslash($raw), true);
        $raw     = is_array($decoded) ? $decoded : null;
    }

    if (! is_array($raw)) {
        return null;
    }

    $first = leadcrm_sanitize_attribution_touch($raw['first_touch'] ?? null);
    $last  = leadcrm_sanitize_attribution_touch($raw['last_touch'] ?? null);

    if ($first === null && $last === null) {
        return null;
    }

    $result = [];
    if ($first !== null) {
        $result['first_touch'] = $first;
    }
    if ($last !== null) {
        $result['last_touch'] = $last;
    }

    return $result;
}

/**
 * সরাসরি PHP $_COOKIE['leadcrm_attr'] থেকে অ্যাট্রিবিউশন ডাটা পড়া।
 */
function leadcrm_get_attribution_from_cookie(): ?array
{
    if (empty($_COOKIE['leadcrm_attr']) || ! is_string($_COOKIE['leadcrm_attr'])) {
        return null;
    }

    return leadcrm_normalize_attribution_data($_COOKIE['leadcrm_attr']);
}


/**
 * HubSpot Tracking Code সক্রিয় থাকলে ব্রাউজারের $_COOKIE['hubspotutk'] পড়া।
 */
function leadcrm_get_hubspot_utk(): ?string
{
    if (empty($_COOKIE['hubspotutk']) || ! is_string($_COOKIE['hubspotutk'])) {
        return null;
    }

    $utk = trim(sanitize_text_field(wp_unslash($_COOKIE['hubspotutk'])));
    return $utk !== '' ? $utk : null;
}