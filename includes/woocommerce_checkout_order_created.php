<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

add_action('woocommerce_checkout_order_created', 'leadcrm_capture_wc_order');
add_action('woocommerce_store_api_checkout_order_processed', 'leadcrm_capture_wc_order');
add_action('woocommerce_payment_complete', 'leadcrm_capture_wc_order');
add_action('woocommerce_order_status_completed', 'leadcrm_capture_wc_order');

function leadcrm_capture_wc_order($order): void
{
    if (! $order instanceof \WC_Order) {
        $order = function_exists('wc_get_order') ? wc_get_order($order) : null;
    }

    if (! $order instanceof \WC_Order) {
        return;
    }

    if (in_array($order->get_status(), ['failed', 'cancelled', 'refunded', 'checkout-draft'], true)) {
        return;
    }

    $paid = $order->is_paid() || in_array($order->get_status(), ['processing', 'completed'], true);

    $attribution = leadcrm_get_attribution_from_cookie();

    $normalized = leadcrm_normalize_lead(
        [
            'name'         => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'email'        => $order->get_billing_email(),
            'phone'        => $order->get_billing_phone(),
            'company_name' => $order->get_billing_company(),
            'status'       => $paid ? 'converted' : 'new',
            'source'       => $paid ? 'woocommerce_order' : 'woocommerce_checkout',
            'meta'         => $attribution !== null ? ['attribution' => $attribution] : [],
        ]
    );

    if ($normalized !== null) {
        leadcrm_capture_lead($normalized);
    }
}