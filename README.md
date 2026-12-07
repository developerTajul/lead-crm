# Lead CRM — Event-Driven WordPress & WooCommerce to HubSpot CRM Integration

**Lead CRM** is a production-grade WordPress plugin engineered to capture, normalize, deduplicate, and synchronize multi-channel leads—complete with **Multi-Touch B2B Attribution & UTM Tracking**—into **HubSpot CRM** with guaranteed delivery using the **Transactional Outbox** pattern.

Designed with clean separation of concerns and fault-tolerant background processing, it decouples high-traffic storefront and webhook ingestion from external third-party API latency and rate limits.

---

## Key Architectural Highlights

- **Multi-Touch B2B Attribution & UTM Tracking (`leadcrm_attr`):**
  - Captures `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `gclid`, `fbclid`, `landing_page`, and `referrer` via a lightweight first-party cookie (`leadcrm_attr`).
  - Preserves immutable **First-Touch (`original_source`)** attribution across returning sessions and lead merges while continuously updating **Last-Touch (`latest_campaign`)** conversion touchpoints.
- **Transactional Outbox Pattern (`wp_leads` + `wp_sync_events`):** Captures incoming leads and queues outbound synchronization events atomically, eliminating data loss during HubSpot API downtime or rate-limiting (`HTTP 429`).
- **Bidirectional HubSpot CRM Synchronization:**
  - **Outbound Sync:** Asynchronous background worker (powered by **Action Scheduler / WP-Cron**) pushes normalized contacts, attribution properties, deals, and lifecycle updates to HubSpot CRM v3 REST API with exponential backoff retries.
  - **Inbound Sync:** Secure webhook listener ingests contact property changes from HubSpot back into WordPress (`wp_crm_mappings`) to maintain a single source of truth.
- **Multi-Channel Lead Ingestion:**
  - **WooCommerce Lifecycle:** Captures completed orders, checkout events, customer registrations, and abandoned checkouts with full session attribution.
  - **Contact Form 7 (CF7):** Injects first-party attribution cookies via hidden fields and hooks into `wpcf7_before_send_mail` without blocking user form responses.
  - **Facebook Lead Ads & WhatsApp Cloud API:** Dedicated REST API webhook endpoints (`X-Hub-Signature-256` verified) + Graph API polling fallback for Meta lead retrieval and inbound WhatsApp messages.
  - **AI Lead-Gen Chatbot & External Webhooks:** Authenticated REST endpoint (`X-AILGC-Signature` HMAC-SHA256 verified) and local WordPress action hook (`ailgc_lead_captured`) accepting structured lead and attribution payloads.
- **Data Normalization & Deduplication:**
  - Enforces **E.164 international phone number sanitization** and canonical email normalization.
  - Prevents duplicate CRM records via deterministic upsert logic (`wp_crm_mappings`) mapped against HubSpot Contact IDs.

---

## System Architecture & Data Flow

```text
┌─────────────────────────────────────────────────────────────────────────┐
│                    First-Party Attribution Layer                        │
│  • Client-Side Cookie (`leadcrm_attr`) capturing UTMs, gclid & fbclid   │
│  • Immutable First-Touch Lock + Dynamic Last-Touch Update               │
└────────────────────────────────────┬────────────────────────────────────┘
                                     │
                                     ▼
┌─────────────────────────────────────────────────────────────────────────┐
│                        Multi-Channel Lead Sources                       │
│  • WooCommerce (Orders / Checkout / Abandoned Cart)                     │
│  • Contact Form 7 (wpcf7_before_send_mail)                              │
│  • Meta Webhooks (Facebook Lead Ads & WhatsApp Inbound)                 │
│  • Standalone AI Lead-Gen Chatbot (HMAC REST Webhook & Local Hook)      │
└────────────────────────────────────┬────────────────────────────────────┘
                                     │
                                     ▼
┌─────────────────────────────────────────────────────────────────────────┐
│               Ingestion, Validation & Normalization Layer               │
│  • Signature Verification (HMAC-SHA256) & Nonce/Token Auth              │
│  • E.164 Phone Sanitization & Canonical Schema + Attribution Mapping    │
└────────────────────────────────────┬────────────────────────────────────┘
                                     │
                     ┌───────────────┴───────────────┐
                     ▼                               ▼
      ┌─────────────────────────────┐ ┌─────────────────────────────┐
      │         `wp_leads`          │ │      `wp_sync_events`       │
      │   Canonical Lead Storage    │ │  Transactional Outbox Queue │
      │   (with `meta_json` attr)   │ │                             │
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

| Table Name        | Purpose                                                                                                                                                 |
| :---------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `wp_leads`        | Stores normalized lead records (`uuid`, `name`, `email`, `phone`, `company_name`, `status`, `source`, `meta_json` including `first_touch`/`last_touch`). |
| `wp_sync_events`  | Outbox event log tracking payload state (`pending`, `processing`, `completed`, `failed`), retry attempts, and API response diagnostics.                 |
| `wp_crm_mappings` | Maintains bidirectional entity mapping between local WordPress lead UUIDs and remote HubSpot Contact IDs (`hubspot_contact_id`).                        |

---

## HubSpot CRM Property Mapping

To sync full multi-touch attribution without hitting HubSpot read-only analytics property restrictions (`hs_analytics_source`), configure the following custom **Single-line text** Contact properties in HubSpot:

| HubSpot Internal Name    | Source Field in Lead CRM                      | Attribution Model / Purpose                       |
| :----------------------- | :-------------------------------------------- | :------------------------------------------------ |
| `original_source`        | `meta.attribution.first_touch.utm_source`     | Immutable First-Touch acquisition channel         |
| `latest_campaign`        | `meta.attribution.last_touch.utm_campaign`    | Last-Touch converting campaign                    |
| `gclid`                  | `last_touch.gclid` (fallback: `first_touch`)  | Google Ads Click ID for offline conversion sync   |
| `fbclid`                 | `last_touch.fbclid` (fallback: `first_touch`) | Meta / Facebook Click ID for ad attribution       |
| `lead_source`            | `lead.source`                                 | Ingestion channel (`contact-form-7`, `ai_chatbot`) |
| `leadbridge_external_id` | `lead.uuid`                                   | Deterministic local UUID reference                |

---

## Requirements

- **PHP:** `8.2` or higher (`declare(strict_types=1);` enforced)
- **WordPress:** `6.4` or higher
- **MySQL / MariaDB:** `8.0+` or `10.6+`
- **Optional Integrations:** WooCommerce `8.0+`, Contact Form 7 `5.8+`, AI Lead-Gen Chatbot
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

// AI Lead-Gen Chatbot HMAC Webhook Secret
define( 'LEADCRM_CHATBOT_SECRET', 'your_chatbot_hmac_secret' );
```

### 3. Webhook Endpoints

Configure the following REST API routes in your external platforms:

- **Meta (Facebook Lead Ads / WhatsApp) Webhook:**
  `POST /wp-json/leadcrm/v1/webhooks/meta` _(Supports `GET` challenge verification)_
- **AI Lead-Gen Chatbot Inbound Webhook:**
  `POST /wp-json/lead-crm/v1/webhooks/chatbot` _(Requires `X-AILGC-Signature` HMAC-SHA256 header)_
- **HubSpot Inbound Sync Webhook:**
  `POST /wp-json/leadcrm/v1/webhooks/hubspot`

---

## Engineering Decisions & Trade-offs

- **Why First-Party Cookie Attribution + Custom HubSpot Properties?**
  HubSpot's native `Original Traffic Source` (`hs_analytics_source`) is read-only via the Contacts API, and privacy-focused browsers often strip third-party tracking scripts. Capturing UTM parameters and click IDs (`gclid`, `fbclid`) in a first-party cookie (`leadcrm_attr`) and mapping them to dedicated custom HubSpot properties guarantees reliable attribution across forms, checkouts, and chatbots.
- **Why Transactional Outbox over Direct Synchronous API Calls?**
  Executing external HTTP requests directly inside checkout or form submission hooks degrades storefront TTFB and risks silent lead loss if HubSpot experiences transient network failures. Writing to `wp_sync_events` guarantees at-least-once delivery with full observability.
- **Why Hybrid Push + Pull for Meta Lead Ads?**
  While Meta's real-time webhooks provide instant lead delivery in verified production environments, pairing the webhook listener with a scheduled/on-demand Graph API poller ensures zero missed leads during webhook downtime or sandbox testing.
- **Strict Data Hygiene at the Boundary:**
  All incoming phone numbers are normalized to E.164 format prior to persistence so downstream CRM matching rules and WhatsApp/SMS workflows operate reliably across international formats.

---

## License

GPL-2.0-or-later — Developed by [devlinkstudios](https://github.com/developerTajul)