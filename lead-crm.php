<?php
declare(strict_types=1);

/**
 * Plugin Name: Lead CRM
 * Description: Minimal lead capture, outbox, and HubSpot sync example.
 * Version:     3.1.0
 * Requires PHP: 8.0
 * Author:      Tajul Islam
 * Text Domain: lead-crm
 */

if (! defined('ABSPATH')) {
    exit;
}

define('LEADCRM_DRAIN_HOOK', 'leadcrm_run_sync_worker');

require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/contact_form_leadcapture.php';
require_once __DIR__ . '/includes/woocommerce_checkout_order_created.php';
require_once __DIR__ . '/includes/lead_normalizer_and_repository.php';
require_once __DIR__ . '/includes/sync_event_repository.php';
require_once __DIR__ . '/includes/hubspot_sync_worker.php';
require_once __DIR__ . '/includes/hubspot_crm_associations.php';
require_once __DIR__ . '/includes/woocommerce_abandoned_checkout.php';

require_once __DIR__ . '/includes/hubspot_inbound_webhook.php';
require_once __DIR__ . '/includes/chatbot_inbound_webhook.php';
require_once __DIR__ . '/includes/meta_inbound_webhook.php';
require_once __DIR__ . '/includes/export_leads_api.php';

require_once __DIR__ . '/includes/attribution_helper.php';

register_activation_hook(__FILE__, 'leadcrm_activate');
register_deactivation_hook(__FILE__, 'leadcrm_deactivate');

function leadcrm_deactivate(): void
{
    wp_clear_scheduled_hook(LEADCRM_DRAIN_HOOK);
}


add_action('wp_enqueue_scripts', 'leadcrm_enqueue_attribution_script');

function leadcrm_enqueue_attribution_script(): void
{
    $script_rel_path = 'assets/js/leadcrm-attribution.js';
    $script_file     = plugin_dir_path(__FILE__) . $script_rel_path;

    if (! file_exists($script_file)) {
        return;
    }

    wp_enqueue_script(
        'leadcrm-attribution',
        plugin_dir_url(__FILE__) . $script_rel_path,
        [],
        (string) filemtime($script_file),
        false // false মানে এটি <head> ট্যাগে লোড হবে, যাতে পেজ লোড হওয়ার সাথে সাথেই UTM ধরতে পারে
    );
}