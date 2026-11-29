<?php

return [

    /*
    |------------------------------------------------------------------
    | CRM application settings
    |------------------------------------------------------------------
    */

    /*
    |------------------------------------------------------------------
    | Legacy platform database (read-only mirror of the old site)
    |------------------------------------------------------------------
    */
    'legacy' => [
        // Master switch for every legacy read (copy tool, poller,
        // segment criteria). Nothing connects when false.
        'enabled' => (bool) env('LEGACY_DB_ENABLED', false),
        'connection' => env('LEGACY_DB_CONNECTION', 'legacy'),
        // The only legacy write is the ticket reply on پرونده مشتری: a separate
        // DB user with INSERT on rayan_ticket_sub and UPDATE on rayan_ticket_group.
        // The CRM never edits users, passwords or installments.
        'write_connection' => env('LEGACY_DB_WRITE_CONNECTION', 'legacy_write'),
        // Per-statement limit on legacy reads (spec 07 §2: 5 s).
        'statement_timeout_seconds' => (int) env('LEGACY_DB_STATEMENT_TIMEOUT', 5),
    ],

    /*
    |------------------------------------------------------------------
    | First accounts (db:seed): the sales manager and the developer who
    | runs the one-time imports. Required outside local; change the
    | passwords after the first login.
    |------------------------------------------------------------------
    */
    'seed_users' => [
        'admin_email' => env('CRM_ADMIN_EMAIL', 'admin@example.com'),
        'admin_password' => env('CRM_ADMIN_PASSWORD'),
        'developer_email' => env('CRM_DEVELOPER_EMAIL', 'developer@example.com'),
        'developer_password' => env('CRM_DEVELOPER_PASSWORD'),
    ],

    /*
    |------------------------------------------------------------------
    | LeadService capture semantics (spec 05 §3)
    |------------------------------------------------------------------
    */
    'lead_service' => [
        // Tehran wall clock: the app renders Jalali dates and treats
        // legacy datetimes as Tehran-local.
        'timezone' => env('CRM_TIMEZONE', 'Asia/Tehran'),
    ],

    /*
    |------------------------------------------------------------------
    | Event intake (spec 03 §1-3)
    |------------------------------------------------------------------
    */
    'events' => [
        // HMAC secret for POST /api/events. Producers sign the raw body:
        // X-Signature: sha256=<hex of HMAC(secret, body)>.
        'secret' => env('CRM_EVENT_SECRET', ''),

        // Polling fallback interval (seconds) for crm:poll-legacy --daemon.
        'poll_interval' => (int) env('CRM_POLL_INTERVAL', 60),

        // Status changes (verified, paid) are looked for only on rows created
        // in the last N days: the legacy update columns have no index.
        'status_lookback_days' => (int) env('CRM_POLL_STATUS_LOOKBACK_DAYS', 90),

        // arm-invest webinar sign-ups arrive as a zero-total paid order for
        // this product (WebinarService::PRODUCT_ID), not in rayan_webinar_users.
        'webinar_product_id' => (int) env('CRM_WEBINAR_PRODUCT_ID', 65),
    ],

    /*
    |------------------------------------------------------------------
    | Phone system (PBX) and SMS (spec 04 §5)
    |------------------------------------------------------------------
    | The bridge host and keys come from the environment, never the repo.
    | All call events and the CDR cron require the shared secret.
    */
    'pbx' => [
        'bridge' => env('CRM_PBX_BRIDGE', ''),
        'secret' => env('CRM_PBX_SECRET', ''),
        'key' => env('CRM_PBX_KEY', ''),
        'office_voice_url' => env('CRM_PBX_VOICE_URL', ''),
    ],

    'sms' => [
        'driver' => 'sms_ir',
        'api_key' => env('CRM_SMS_API_KEY'),
        'base_url' => env('CRM_SMS_BASE_URL', 'https://api.sms.ir'),
        // Per agent per day; the provider bills every message.
        'daily_limit' => (int) env('CRM_SMS_DAILY_LIMIT', 200),
    ],

    'currency' => env('CRM_CURRENCY', 'تومان'),

    /*
    |------------------------------------------------------------------
    | «ورود به‌جای کاربر» on the PWA (arm-invest, spec 07 §4.2)
    |------------------------------------------------------------------
    | The CRM asks the PWA API for a one-time link; the PWA signs the
    | user in itself. All three must be set, or the action answers 503.
    | The host is never guessed from the request.
    */
    'pwa' => [
        'url' => env('CUSTOMER_PWA_URL'),
        'api_url' => env('CUSTOMER_PWA_API_URL'),
        'impersonation_secret' => env('CUSTOMER_PWA_IMPERSONATION_SECRET'),
    ],

    'commission' => [
        // Design A sync gate (09 §2.1): only invoices dated on or after
        // this earn; empty = the sync is off.
        'start_at' => env('CRM_COMMISSION_START_AT', ''),
        'default_percent' => (float) env('CRM_COMMISSION_DEFAULT_PERCENT', 2),
    ],

    // «ارجاع روز» board (editable in «تنظیمات فروش»): a «در انتظار پرداخت» lead returns to
    // «تماس گرفته نشده» after waiting_days, and turns red from waiting_late_days.
    'board' => [
        'waiting_days' => (int) env('CRM_BOARD_WAITING_DAYS', 14),
        'waiting_late_days' => (int) env('CRM_BOARD_WAITING_LATE_DAYS', 10),
    ],

    'capture' => [
        'throttle' => (int) env('CRM_CAPTURE_THROTTLE', 30),
    ],

    'subscriptions' => [
        // «تمدید اشتراک» on the agent dashboard: app subscriptions of my
        // leads ending within this many days.
        'renewal_window' => (int) env('CRM_SUBSCRIPTION_RENEWAL_WINDOW', 30),
    ],

    'import' => [
        // skip: rows whose phone matches an existing open lead are counted
        // as duplicates and not imported (safe default — re-importing the
        // same file imports nothing). import: allow them through (e.g.
        // first migration of a legacy CRM).
        'duplicate' => env('CRM_IMPORT_DUPLICATE', 'skip'),
    ],

    /*
    |------------------------------------------------------------------
    | External lead database sync
    |------------------------------------------------------------------
    | Column mapping used by `crm:sync-external-leads` so that any
    | foreign table can be ingested without touching its schema.
    */
    'external_sync' => [
        'enabled' => (bool) env('EXTERNAL_SYNC_ENABLED', false),

        /*
        | One entry per external database. Each names the DB connection
        | (config/database.php), the table, the ordering/reference column
        | and the column mapping. `crm:sync-external-leads <name>` syncs
        | one connection, --all syncs every connection.
        */
        'connections' => [
            'external' => [
                'connection' => env('EXTERNAL_SYNC_CONNECTION', 'external'),
                'table' => env('EXTERNAL_SYNC_TABLE', 'external_leads'),
                'reference_column' => env('EXTERNAL_SYNC_REF_COLUMN', 'id'),
                'source_name' => env('EXTERNAL_SYNC_SOURCE_NAME', 'External DB'),
                'columns' => [
                    'name' => env('EXTERNAL_SYNC_COL_NAME', 'full_name'),
                    'phone' => env('EXTERNAL_SYNC_COL_PHONE', 'phone'),
                    'email' => env('EXTERNAL_SYNC_COL_EMAIL', 'email'),
                ],
            ],
        ],

        // Legacy flat keys kept for backwards compatibility (the
        // command falls back to them for the "external" connection).
        'connection' => env('EXTERNAL_SYNC_CONNECTION', 'external'),
        'table' => env('EXTERNAL_SYNC_TABLE', 'external_leads'),
        'reference_column' => env('EXTERNAL_SYNC_REF_COLUMN', 'id'),
        'columns' => [
            'name' => env('EXTERNAL_SYNC_COL_NAME', 'full_name'),
            'phone' => env('EXTERNAL_SYNC_COL_PHONE', 'phone'),
            'email' => env('EXTERNAL_SYNC_COL_EMAIL', 'email'),
            'source' => env('EXTERNAL_SYNC_COL_SOURCE', 'source_name'),
        ],
    ],

];
