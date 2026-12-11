<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name).
    // EA-3 (E-01/F-02): engage:housekeeping sends signing reminders, expiry warnings and expiry notices;
    // engage:finalise-pending produces and emails a signed agreement whose first finishing attempt failed.
    // Full names on purpose: a short needle such as 'engage:' would also wake dotengage:team-activity-report.
    // engage:meetings-clean and engage:verify-audit send no mail and stay paused under the owner's order.
    'essential' => [
        'engage:housekeeping',
        'engage:finalise-pending',
        // Digital office, O5: tells each company's InfoDot office what waits for its people (it notifies them there).
        'engage:report-activity',
    ],
];
