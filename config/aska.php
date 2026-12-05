<?php

return [
    // Independent of the SSO issuer, which may point to a local development portal.
    'school_directory_url' => env('ASKA_SCHOOL_DIRECTORY_URL', 'https://admin.sudindikju2.com/portal/api/schools/search'),
    'portal_url' => env('ASKA_PORTAL_URL', 'https://admin.sudindikju2.com/portal'),
    'excluded_school_npsns' => ['99999999'],
    // Verified by NPSN against official education references on 2026-12-04.
    // Keep ASKA's source records unchanged; correct the SD reporting scope here.
    'education_level_corrections' => [
        '69857156' => [
            'name' => 'UMMATAN WASATHAN', 'level' => 'TK',
            'source' => 'https://referensi.data.kemendikdasmen.go.id/satpen/detail/69857156',
        ],
        '69857086' => [
            'name' => 'TK.KELAPA GADING HI', 'level' => 'TK',
            'source' => 'https://referensi.data.kemendikdasmen.go.id/pendidikan/npsn/69857086',
        ],
        '69912051' => [
            'name' => 'KB PAUD AL FAUZANIYYAH', 'level' => 'KB',
            'source' => 'https://referensi.data.kemendikdasmen.go.id/pendidikan/paud/016104/3',
        ],
        // Verified against the official education reference on 2026-12-05.
        '69857208' => [
            'name' => 'KB AL ISTIQOMAH', 'level' => 'KB',
            'source' => 'https://referensi.data.kemendikdasmen.go.id/pendidikan/npsn/69857208',
        ],
    ],
];
