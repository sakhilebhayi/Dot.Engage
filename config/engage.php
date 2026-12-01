<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Outside participants
    |--------------------------------------------------------------------------
    | People invited to an engagement do not need an account. They open an emailed link, prove they own the
    | address with a one-time code, and then reach only that engagement.
    */
    'invitation_days' => (int) env('ENGAGE_INVITATION_DAYS', 14),
    'code_minutes' => (int) env('ENGAGE_CODE_MINUTES', 10),
    // EA-4 (P-04): an engagement that closed without a signed agreement (cancelled, declined, expired) is removed this
    // many months after it closed, documents, people and history included. Signed agreements follow retention_years.
    'closed_retention_months' => (int) env('ENGAGE_CLOSED_RETENTION_MONTHS', 24),
    'code_attempts' => (int) env('ENGAGE_CODE_ATTEMPTS', 5),
    // Wrong codes allowed over the whole life of one invitation link; then the link stops working and the owner is told.
    'code_failures_max' => (int) env('ENGAGE_CODE_FAILURES_MAX', 15),
    'code_resend_seconds' => (int) env('ENGAGE_CODE_RESEND_SECONDS', 60),
    'session_hours' => (int) env('ENGAGE_SESSION_HOURS', 12),

    /*
    |--------------------------------------------------------------------------
    | Documents
    |--------------------------------------------------------------------------
    */
    'max_upload_kb' => (int) env('ENGAGE_MAX_UPLOAD_KB', 20480),
    // Signed agreements are kept at least this long (years); a business that holds one cannot be deleted before then.
    'retention_years' => (int) env('ENGAGE_RETENTION_YEARS', 7),

    /*
    |--------------------------------------------------------------------------
    | Signing
    |--------------------------------------------------------------------------
    */
    'signing' => [
        'default_days' => (int) env('ENGAGE_SIGNING_DAYS', 14),
        'reminder_days' => (int) env('ENGAGE_SIGNING_REMINDER_DAYS', 3),
        'max_reminders' => (int) env('ENGAGE_SIGNING_MAX_REMINDERS', 5),
        // RFC 3161 timestamp authority. Off until the owner chooses one; only the document hash is sent.
        'tsa_url' => env('ENGAGE_TSA_URL'),
        'tsa_timeout' => (int) env('ENGAGE_TSA_TIMEOUT', 8),
        // 32 random bytes, base64. Leave empty to derive the seal key from APP_KEY.
        'seal_seed' => env('ENGAGE_SEAL_SEED'),
        // Public keys (hex, comma separated) of earlier seal keys whose seals /verify still accepts. The current key is
        // always accepted. When ENGAGE_SEAL_SEED is set, the key derived from APP_KEY stays accepted too unless
        // ENGAGE_SEAL_TRUST_APP_KEY=false, so agreements sealed before the switch keep verifying.
        'seal_trusted_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENGAGE_SEAL_TRUSTED_KEYS', ''))))),
        'seal_trust_app_key' => (bool) env('ENGAGE_SEAL_TRUST_APP_KEY', true),
        // After completion, outside signers keep access to download the signed copy for this many days.
        'completed_access_days' => (int) env('ENGAGE_COMPLETED_ACCESS_DAYS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Meetings
    |--------------------------------------------------------------------------
    | Browsers connect to each other directly (WebRTC). STUN is enough for most networks; a TURN relay is
    | needed for the rest (strict firewalls, some mobile networks). Set ENGAGE_TURN_URLS to enable it:
    |  - with ENGAGE_TURN_SECRET the server mints short-lived credentials (coturn "use-auth-secret"), or
    |  - with ENGAGE_TURN_USERNAME and ENGAGE_TURN_CREDENTIAL it hands out those fixed ones.
    */
    'rtc' => [
        'stun_urls' => array_filter(array_map('trim', explode(',', (string) env('ENGAGE_STUN_URLS', 'stun:stun.cloudflare.com:3478,stun:stun.l.google.com:19302')))),
        'turn_urls' => array_filter(array_map('trim', explode(',', (string) env('ENGAGE_TURN_URLS', '')))),
        'turn_secret' => env('ENGAGE_TURN_SECRET'),
        'turn_username' => env('ENGAGE_TURN_USERNAME'),
        'turn_credential' => env('ENGAGE_TURN_CREDENTIAL'),
        'turn_ttl' => (int) env('ENGAGE_TURN_TTL', 3600),
        'max_participants' => (int) env('ENGAGE_MEETING_MAX', 6),
        'waiting_room' => (bool) env('ENGAGE_WAITING_ROOM', true),
        'empty_minutes' => (int) env('ENGAGE_MEETING_EMPTY_MINUTES', 10),
        'max_hours' => (int) env('ENGAGE_MEETING_MAX_HOURS', 8),
    ],
];
