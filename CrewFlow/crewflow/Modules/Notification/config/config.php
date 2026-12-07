<?php

return [
    'name' => 'Notification',

    // Alarms are kept for the worker's in-app list. The email about the same event comes from the Shift
    // module; set ALARM_EMAILS=true to have the alarm mail itself as well (two mails per event).
    'alarm_emails' => env('ALARM_EMAILS', false),
];
