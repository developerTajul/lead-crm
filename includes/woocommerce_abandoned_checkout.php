<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// ১. Block Checkout: কাস্টমার ইমেইল, নাম বা ঠিকানা টাইপ করে পরের ঘরে গেলেই ফায়ার হয়
add_action('woocommerce_store_api_cart_update_customer_from_request', 'leadcrm_capture_wc_store_api_customer', 10, 2);
add_action('woocommerce_store_api_checkout_update_order_from_request', 'leadcrm_capture_wc_block_abandoned_checkout', 10, 2);

// ২. Classic Checkout: AJAX আপডেটের সময় ফায়ার হয়
add_action('woocommerce_checkout_update_order_review', 'leadcrm_capture_wc_classic_abandoned_checkout');

/**
 * Capture lead when customer updates billing/shipping info in Block Checkout (/wc/store/v1/cart/update-customer).
 */
function leadcrm_capture_wc_store_api_customer(\WC_Customer $customer, \WP_REST_Request $request): void
{
    $billing  = (array) $request->get_param('billing_address');
    $shipping = (array) $request->get_param('shipping_address');

    $first_name = (string) ($billing['first_name'] ?? $shipping['first_name'] ?? $customer->get_billing_first_name() ?: $customer->get_shipping_first_name());
    $last_name  = (string) ($billing['last_name'] ?? $shipping['last_name'] ?? $customer->get_billing_last_name() ?: $customer->get_shipping_last_name());
    $email      = (string) ($billing['email'] ?? $customer->get_billing_email());
    $phone      = (string) ($billing['phone'] ?? $shipping['phone'] ?? $customer->get_billing_phone() ?: $customer->get_shipping_phone());
    $company    = (string) ($billing['company'] ?? $shipping['company'] ?? $customer->get_billing_company() ?: $customer->get_shipping_company());

    $attribution = leadcrm_get_attribution_from_cookie();

    $normalized = leadcrm_normalize_lead(
        [
            'name'         => trim($first_name . ' ' . $last_name),
            'email'        => $email,
            'phone'        => $phone,
            'company_name' => $company,
            'status'       => 'new',
            'source'       => 'woocommerce_abandoned_checkout',
            'meta'         => $attribution !== null ? ['attribution' => $attribution] : [],
        ]
    );

    if ($normalized !== null) {
        leadcrm_capture_lead($normalized);
    }
}

/**
 * Capture abandoned checkout leads from WooCommerce Block Checkout draft order (/wc/store/v1/checkout).
 */
function leadcrm_capture_wc_block_abandoned_checkout(\WC_Order $order, \WP_REST_Request $request): void
{
    if ($order->get_status() !== 'checkout-draft') {
        return;
    }

    $billing  = (array) $request->get_param('billing_address');
    $shipping = (array) $request->get_param('shipping_address');

    $first_name = (string) ($billing['first_name'] ?? $shipping['first_name'] ?? $order->get_billing_first_name() ?: $order->get_shipping_first_name());
    $last_name  = (string) ($billing['last_name'] ?? $shipping['last_name'] ?? $order->get_billing_last_name() ?: $order->get_shipping_last_name());
    $email      = (string) ($billing['email'] ?? $order->get_billing_email());
    $phone      = (string) ($billing['phone'] ?? $shipping['phone'] ?? $order->get_billing_phone() ?: $order->get_shipping_phone());
    $company    = (string) ($billing['company'] ?? $shipping['company'] ?? $order->get_billing_company() ?: $order->get_shipping_company());

    $attribution = leadcrm_get_attribution_from_cookie();

    $normalized = leadcrm_normalize_lead(
        [
            'name'         => trim($first_name . ' ' . $last_name),
            'email'        => $email,
            'phone'        => $phone,
            'company_name' => $company,
            'status'       => 'new',
            'source'       => 'woocommerce_abandoned_checkout',
            'meta'         => $attribution !== null ? ['attribution' => $attribution] : [],
        ]
    );

    if ($normalized !== null) {
        leadcrm_capture_lead($normalized);
    }
}

/**
 * Capture abandoned checkout leads in real time from WooCommerce Classic Checkout (AJAX).
 */
function leadcrm_capture_wc_classic_abandoned_checkout(string $post_data): void
{
    parse_str($post_data, $fields);
    if (! is_array($fields)) {
        return;
    }

    $first_name = isset($fields['billing_first_name']) && is_scalar($fields['billing_first_name']) ? (string) $fields['billing_first_name'] : '';
    $last_name  = isset($fields['billing_last_name']) && is_scalar($fields['billing_last_name']) ? (string) $fields['billing_last_name'] : '';
    $email      = isset($fields['billing_email']) && is_scalar($fields['billing_email']) ? (string) $fields['billing_email'] : '';
    $phone      = isset($fields['billing_phone']) && is_scalar($fields['billing_phone']) ? (string) $fields['billing_phone'] : '';
    $company    = isset($fields['billing_company']) && is_scalar($fields['billing_company']) ? (string) $fields['billing_company'] : '';

    $attribution = leadcrm_get_attribution_from_cookie();
    
    $normalized = leadcrm_normalize_lead(
        [
            'name'         => trim($first_name . ' ' . $last_name),
            'email'        => $email,
            'phone'        => $phone,
            'company_name' => $company,
            'status'       => 'new',
            'source'       => 'woocommerce_abandoned_checkout',
            'meta'         => $attribution !== null ? ['attribution' => $attribution] : [],
        ]
    );

    if ($normalized !== null) {
        leadcrm_capture_lead($normalized);
    }
}