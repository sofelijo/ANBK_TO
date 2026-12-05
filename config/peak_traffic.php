<?php

return [
    // This one-off restriction expires after the December 2026 exam sessions.
    'background_connection' => env('PEAK_BACKGROUND_CONNECTION', 'redis'),
    'timezone' => 'Asia/Jakarta',
    'roles' => ['sub_admin', 'teacher'],
    'dates' => ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'],
    'starts_at' => '06:30',
    'ends_at' => '12:30',
];
