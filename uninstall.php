<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (! defined('LEADCRM_DRAIN_HOOK')) {
    define('LEADCRM_DRAIN_HOOK', 'leadcrm_run_sync_worker');
}

/** Tables are kept unless the site explicitly opts in to data removal. */
function leadcrm_uninstall_should_drop_tables(): bool
{
    $drop = defined('LEADCRM_REMOVE_DATA_ON_UNINSTALL') && LEADCRM_REMOVE_DATA_ON_UNINSTALL;
    $option = get_option('leadcrm_remove_data_on_uninstall', false);

    if (in_array($option, [true, 1, '1', 'yes', 'true', 'on'], true)) {
        $drop = true;
    }

    return (bool) apply_filters('leadcrm_uninstall_drop_tables', $drop);
}

function leadcrm_uninstall_site_data(): void
{
    global $wpdb;

    $drop = leadcrm_uninstall_should_drop_tables();

    wp_clear_scheduled_hook(LEADCRM_DRAIN_HOOK);

    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'leadcrm\_%'");
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_leadcrm\_%'");
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_timeout\_leadcrm\_%'");
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_site\_transient\_leadcrm\_%'");
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_site\_transient\_timeout\_leadcrm\_%'");

    if (! $drop) {
        return;
    }

    foreach (['crm_mappings', 'sync_events', 'leads'] as $table) {
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$table}");
    }
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids']) as $site_id) {
        switch_to_blog((int) $site_id);
        leadcrm_uninstall_site_data();
        restore_current_blog();
    }
} else {
    leadcrm_uninstall_site_data();
}
