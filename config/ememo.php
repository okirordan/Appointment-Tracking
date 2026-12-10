<?php

/*
| e-Memo module (docs/ememo/IMPLEMENTATION_PLAN.md).
|
| The module ships switched off. Turn it on with EMEMO_ENABLED=true once the
| go-live checklist is complete. Business settings (turnaround times, office
| hours, reference patterns and so on) live in the settings table and are
| managed through EMemoSettings, not here.
*/

return [
    'enabled' => (bool) env('EMEMO_ENABLED', false),

    // All working-day clocks run in Kampala time, whatever the server zone.
    'timezone' => env('EMEMO_TIMEZONE', 'Africa/Kampala'),

    // Private disk for memo attachments, scans and signature images.
    'disk' => env('EMEMO_DISK', 'local'),

    // Address line on memos whose letterhead has none of its own.
    'letterhead_address' => env('EMEMO_LETTERHEAD_ADDRESS', 'Embassy House, King George VI Way · P.O. Box 7063, Kampala'),

    // File types accepted as memo attachments (the size limit is a setting).
    'attachment_types' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'jpg', 'jpeg', 'png'],

    // Show the one-time signing code on the page. Left unset, it shows in development
    // and test environments only. It never shows when APP_ENV is production.
    'show_signing_code' => env('EMEMO_SHOW_SIGNING_CODE'),

    // Training data mirroring the prototype. Never runs in production.
    'demo_seed' => (bool) env('EMEMO_DEMO_SEED', false),
];
