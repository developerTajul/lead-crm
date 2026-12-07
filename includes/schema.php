<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

if (! defined('LEADCRM_SCHEMA_VERSION')) {
    define('LEADCRM_SCHEMA_VERSION', '3.2.0');
}

add_action('plugins_loaded', 'leadcrm_maybe_upgrade_schema');

/** Three tables: leads, outbox events, and CRM mappings. */
function leadcrm_schema(): array
{
    global $wpdb;
    $charset = $wpdb->get_charset_collate();

    return [
        "CREATE TABLE {$wpdb->prefix}leads (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            uuid varchar(36) NOT NULL,
            name varchar(255) DEFAULT NULL,
            email varchar(191) DEFAULT NULL,
            phone varchar(50) DEFAULT NULL,
            company_name varchar(255) DEFAULT NULL,
            website_url varchar(255) DEFAULT NULL,
            status varchar(50) NOT NULL DEFAULT 'new',
            source varchar(50) DEFAULT NULL,
            meta_json longtext DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY leads_uuid (uuid),
            UNIQUE KEY leads_email (email),
            KEY leads_phone (phone),
            KEY leads_status_source (status, source),
            KEY leads_updated_at (updated_at)
        ) $charset;",

        "CREATE TABLE {$wpdb->prefix}sync_events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            local_entity_id bigint(20) unsigned DEFAULT NULL,
            idempotency_key varchar(191) NOT NULL,
            provider varchar(50) NOT NULL,
            event_type varchar(100) NOT NULL,
            payload_json longtext NOT NULL,
            status varchar(30) NOT NULL DEFAULT 'pending',
            attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
            next_retry_at datetime DEFAULT NULL,
            last_error text,
            processed_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY sync_events_key (idempotency_key),
            KEY sync_events_poll (status, next_retry_at, id),
            KEY sync_events_entity (local_entity_id)
        ) $charset;",

        "CREATE TABLE {$wpdb->prefix}crm_mappings (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            local_entity_id bigint(20) unsigned NOT NULL,
            provider varchar(50) NOT NULL,
            crm_record_id varchar(100) NOT NULL,
            last_synced_hash varchar(64) DEFAULT NULL,
            last_synced_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY crm_mappings_local (local_entity_id, provider),
            UNIQUE KEY crm_mappings_remote (provider, crm_record_id)
        ) $charset;",
    ];
}

function leadcrm_install_schema(): void
{
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    foreach (leadcrm_schema() as $sql) {
        dbDelta($sql);
    }
}

function leadcrm_maybe_upgrade_schema(): void
{
    if (get_option('leadcrm_schema_version') !== LEADCRM_SCHEMA_VERSION) {
        leadcrm_install_schema();
        update_option('leadcrm_schema_version', LEADCRM_SCHEMA_VERSION);
    }
}

function leadcrm_activate(): void
{
    leadcrm_install_schema();
    update_option('leadcrm_schema_version', LEADCRM_SCHEMA_VERSION);
}
