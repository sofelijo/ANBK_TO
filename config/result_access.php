<?php

return [
    // Initial result admissions across all schools; capacity still requires load testing.
    'releases_per_second' => max(1, min(20, (int) env('TOA_RESULT_RELEASES_PER_SECOND', 4))),
];
