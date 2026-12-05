<?php

return [
    // Grant future Sub Admin capabilities by exact named route, after reviewing
    // the controller's authorization and data scope.
    'sub_admin_write_routes' => ['schedules.quota.review', 'retakes.review'],
];
