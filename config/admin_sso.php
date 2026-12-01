<?php

return [
    'enabled' => env('ADMIN_SSO_ENABLED', false),
    'allow_local_http' => env('ADMIN_SSO_ALLOW_LOCAL_HTTP', false),
    'local_http_hosts' => array_filter(array_map('trim', explode(',', env('ADMIN_SSO_LOCAL_HTTP_HOSTS', '')))),
    'issuer' => env('ADMIN_SSO_ISSUER', 'https://admin.sudindikju2.com'),
    'client_id' => 'toa',
    'client_secret' => env('ADMIN_SSO_CLIENT_SECRET', ''),
    'redirect_uri' => env('ADMIN_SSO_REDIRECT_URI', rtrim(env('APP_URL', 'https://toa.sudindikju2.com'), '/').'/auth/sso/admin/callback'),
];
