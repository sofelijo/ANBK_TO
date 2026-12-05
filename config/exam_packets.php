<?php

return [
    'enabled' => env('EXAM_PACKET_CACHE', true),
    'max_downloads' => 8,
    'download_lease_seconds' => 45,
    'cache_days' => 14,
];
