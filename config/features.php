<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Izin Datang Terlambat (IDT)
    |--------------------------------------------------------------------------
    |
    | Kill switch for new IDT submissions from the mobile app. Turning it off
    | only closes new submissions: notices that already exist keep locking
    | check-in / check-out until the work start time, so the admin rule is
    | never bypassed. On a server with a cached configuration, run
    | `php artisan config:cache` after changing the value.
    |
    */

    'late_arrival_notice' => (bool) env('AURA_IDT_ENABLED', true),

];
