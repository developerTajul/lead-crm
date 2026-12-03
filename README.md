# Lead CRM — Event-Driven WordPress & WooCommerce to HubSpot CRM Integration

**Lead CRM** is a production-grade WordPress plugin engineered to capture, normalize, deduplicate, and synchronize multi-channel leads into **HubSpot CRM** with guaranteed delivery using the **Transactional Outbox** pattern.

Designed with clean separation of concerns and fault-tolerant background processing, it decouples high-traffic storefront and webhook ingestion from external third-party API latency and rate limits.

---

## Key Architectural Highlights

- **Transactional Outbox Pattern (`wp_leads` + `wp_sync_events`):** Captures incoming leads and queues outbound synchronization events atomically, eliminating data loss during HubSpot API downtime or rate-limiting (`HTTP 429`).
- **Bidirectional HubSpot CRM Synchronization:**
  - **Outbound Sync:** Asynchronous background worker (powered by **Action Scheduler / WP-Cron**) pushes normalized contacts, deals, and lifecycle updates to HubSpot CRM v3 REST API with exponential backoff retries.
  - **Inbound Sync:** Secure webhook listener ingests contact property changes from HubSpot back into WordPress (`wp_crm_mappings`) to maintain a single source of truth.
- **Multi-Channel Lead Ingestion:**
  - **WooCommerce Lifecycle:** Captures completed orders, checkout events, customer registrations, and abandoned checkouts.
  - **Contact Form 7 (CF7):** Hooks into `wpcf7_before_send_mail` to capture form submissions without blocking user form responses.
  - **Facebook Lead Ads & WhatsApp Cloud API:** Dedicated REST API webhook endpoints (`X-Hub-Signature-256` verified) + Graph API polling fallback for Meta lead retrieval and inbound WhatsApp messages.
  - **AI Lead-Gen Chatbot & External Webhooks:** Authenticated REST endpoint accepting structured lead payloads from standalone chatbot plugins or external automation tools (e.g., n8n).
- **Data Normalization & Deduplication:**
  - Enforces **E.164 international phone number sanitization** and canonical email normalization.
  - Prevents duplicate CRM records via deterministic upsert logic (`wp_crm_mappings`) mapped against HubSpot Contact IDs.

---

## System Architecture & Data Flow

```text
┌─────────────────────────────────────────────────────────────────────────┐
│                        Multi-Channel Lead Sources                       │
│  • WooCommerce (Orders / Checkout / Abandoned Cart)                     │
│  • Contact Form 7 (wpcf7_before_send_mail)                              │
│  • Meta Webhooks (Facebook Lead Ads & WhatsApp Inbound)                 │
│  • Standalone AI Lead-Gen Chatbot / External REST Webhooks              │
└────────────────────────────────────┬────────────────────────────────────┘
                                     │
                                     ▼
┌─────────────────────────────────────────────────────────────────────────┐
│               Ingestion, Validation & Normalization Layer               │
│  • Signature Verification (HMAC-SHA256) & Nonce/Token Auth              │
│  • E.164 Phone Sanitization & Canonical Schema Mapping                  │
└────────────────────────────────────┬────────────────────────────────────┘
                                     │
                     ┌───────────────┴───────────────┐
                     ▼                               ▼
      ┌─────────────────────────────┐ ┌─────────────────────────────┐
      │         `wp_leads`          │ │      `wp_sync_events`       │
      │   Canonical Lead Storage    │ │  Transactional Outbox Queue │
      └─────────────────────────────┘ └──────────────┬──────────────┘
                                                     │
                                                     ▼ (Async Worker)
                                      ┌─────────────────────────────┐
                                      │    HubSpot CRM v3 API       │
                                      │  Upsert & `wp_crm_mappings` │
                                      └─────────────────────────────┘
```

---

## Database Schema

The plugin manages custom relational tables tailored for high-throughput ingestion and auditability:

| Table Name        | Purpose                                                                                                                                 |
| :---------------- | :-------------------------------------------------------------------------------------------------------------------------------------- |
| `wp_leads`        | Stores normalized lead records (`uuid`, `name`, `email`, `phone`, `company_name`, `status`, `source`, `meta_json`).                     |
| `wp_sync_events`  | Outbox event log tracking payload state (`pending`, `processing`, `completed`, `failed`), retry attempts, and API response diagnostics. |
| `wp_crm_mappings` | Maintains bidirectional entity mapping between local WordPress lead UUIDs and remote HubSpot Contact IDs (`hubspot_contact_id`).        |

---

## Requirements

- **PHP:** `8.2` or higher (`declare(strict_types=1);` enforced)
- **WordPress:** `6.4` or higher
- **MySQL / MariaDB:** `8.0+` or `10.6+`
- **Optional Integrations:** WooCommerce `8.0+`, Contact Form 7 `5.8+`
- **External Credentials:** HubSpot Private App Access Token, Meta App Secret & Page Access Token (for Facebook Lead Ads / WhatsApp)

---

## Installation & Configuration

### 1. Plugin Installation

1. Clone or upload the `lead-crm` directory into `/wp-content/plugins/`.
2. Activate **Lead CRM** via **WordPress Admin → Plugins** (automatically runs custom table migrations).

### 2. Environment Secrets (`wp-config.php`)

For production security, define sensitive API credentials as constants in your `wp-config.php` file rather than storing raw secrets in the database:

```php
// HubSpot Private App Token
define( 'LEADCRM_HUBSPOT_ACCESS_TOKEN', 'pat-na1-xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx' );

// Meta / Facebook Lead Ads & WhatsApp Webhooks
define( 'LEADCRM_META_APP_SECRET', 'your_meta_app_secret' );
define( 'LEADCRM_META_VERIFY_TOKEN', 'your_custom_webhook_verify_token' );
define( 'LEADCRM_META_PAGE_ACCESS_TOKEN', 'your_meta_page_access_token' );

// External Webhook / AI Chatbot Bearer Token
define( 'LEADCRM_WEBHOOK_SECRET', 'your_internal_webhook_secret' );
```

### 3. Webhook Endpoints

Configure the following REST API routes in your external platforms:

- **Meta (Facebook Lead Ads / WhatsApp) Webhook:**
  `POST /wp-json/leadcrm/v1/webhooks/meta` _(Supports `GET` challenge verification)_
- **External / AI Chatbot Lead Ingestion:**
  `POST /wp-json/leadcrm/v1/leads` _(Requires `Authorization: Bearer <LEADCRM_WEBHOOK_SECRET>`)_
- **HubSpot Inbound Sync Webhook:**
  `POST /wp-json/leadcrm/v1/webhooks/hubspot`

---

## Engineering Decisions & Trade-offs

- **Why Transactional Outbox over Direct Synchronous API Calls?**
  Executing external HTTP requests directly inside checkout or form submission hooks degrades storefront TTFB and risks silent lead loss if HubSpot experiences transient network failures. Writing to `wp_sync_events` guarantees at-least-once delivery with full observability.
- **Why Hybrid Push + Pull for Meta Lead Ads?**
  While Meta's real-time webhooks provide instant lead delivery in verified production environments, pairing the webhook listener with a scheduled/on-demand Graph API poller ensures zero missed leads during webhook downtime or sandbox testing.
- **Strict Data Hygiene at the Boundary:**
  All incoming phone numbers are normalized to E.164 format prior to persistence so downstream CRM matching rules and WhatsApp/SMS workflows operate reliably across international formats.

---

## License

GPL-2.0-or-later — Developed by [devlinkstudios](https://github.com/developerTajul)
