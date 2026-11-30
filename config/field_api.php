<?php

/*
| Field Operations integration API (read + payment intake) for the Howlader
| Field App backend. Additive module: nothing here changes existing behaviour.
| Off unless FIELD_API_ENABLED=true. See docs/field-api/README.md.
*/

return [
    'enabled' => (bool) env('FIELD_API_ENABLED', false),

    // SHA-256 hex of the bearer token(s). Two slots allow rotation without downtime.
    'token_sha256' => array_values(array_filter([
        env('FIELD_API_TOKEN_SHA256'),
        env('FIELD_API_TOKEN_NEXT_SHA256'),
    ])),

    // users.id of the dedicated integration user (must NOT be an admin; see README).
    'integration_user_id' => env('FIELD_API_USER_ID') !== null ? (int) env('FIELD_API_USER_ID') : null,

    // Oldest collection date (in days before today, Asia/Dhaka) the API accepts.
    // Empty or unset = no limit (owner decision OD-28, 2026-11-18: a collection of any past date is accepted,
    // as the office can with `backdate-sales-invoice`). A future date is always refused.
    'max_backdate_days' => is_numeric(env('FIELD_API_MAX_BACKDATE_DAYS')) ? (int) env('FIELD_API_MAX_BACKDATE_DAYS') : null,

    'page_size_default' => 100,
    'page_size_max' => 200,
    'recent_payments_per_customer' => 20,

    // Requests per minute for the integration token.
    'rate_per_minute' => (int) env('FIELD_API_RATE_PER_MINUTE', 300),

    // Change webhooks to the field system (docs/field-api/README.md, "Change webhooks").
    // Off unless FIELD_WEBHOOK_ENABLED=true: then changes are recorded in field_webhook_events and
    // sent to FIELD_WEBHOOK_URL, signed with FIELD_WEBHOOK_SECRET. A failed send never affects the ERP request.
    'webhook' => [
        'enabled' => (bool) env('FIELD_WEBHOOK_ENABLED', false),
        'url' => (string) env('FIELD_WEBHOOK_URL', ''),
        'secret' => (string) env('FIELD_WEBHOOK_SECRET', ''),
        'timeout_seconds' => 5,
        // Repeated changes to the same record within this many seconds become one event (until its first send).
        'coalesce_seconds' => (int) env('FIELD_WEBHOOK_COALESCE_SECONDS', 10),
        // Wait after the 1st, 2nd, 3rd, 4th+ failed attempt; retries stop once an event is older than max_age_hours.
        'backoff_seconds' => [60, 300, 900, 3600],
        'max_age_hours' => 24,
        // Sent (and given-up) events are deleted after this many days.
        'retention_days' => 7,
    ],
];
