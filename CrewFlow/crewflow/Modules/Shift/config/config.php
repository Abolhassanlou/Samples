<?php

return [
    'name' => 'Shift',

    // Master switch for every email a worker gets about a shift (assigned,
    // confirmed, removed, changed, cancelled, reminders). Set SHIFT_EMAILS=false
    // to silence them, e.g. while testing against real addresses.
    'emails_enabled' => env('SHIFT_EMAILS', true),

    // Where the "Confirm it here" links in those emails point (the worker
    // portal's base URL — the mail adds /jobs).
    'worker_portal_url' => env('WORKER_PORTAL_BASE_URL', 'http://localhost:5174'),

    // How long before a shift starts each reminder goes out, in minutes.
    'reminder_day_minutes' => 24 * 60,
    'reminder_hour_minutes' => 60,
];
