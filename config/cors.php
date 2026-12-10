<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // The two portals' addresses. A trailing slash or a path in .env would make the browser's Origin
    // (scheme://host[:port], never a slash) fail to match, so only scheme://host[:port] is kept.
    // CORS_EXTRA_ORIGINS takes more, comma-separated (e.g. a www. variant or a staging site).
    'allowed_origins' => array_values(array_unique(array_filter(array_map(
        function ($url) {
            $p = parse_url(trim((string) $url));

            return empty($p['scheme']) || empty($p['host']) ? null
                : strtolower($p['scheme'].'://'.$p['host']).(isset($p['port']) ? ':'.$p['port'] : '');
        },
        array_merge(
            [env('STUDENT_PORTAL_URL', 'http://localhost:3000'), env('ADMIN_PORTAL_URL', 'http://localhost:3001')],
            explode(',', (string) env('CORS_EXTRA_ORIGINS', 'https://admin.bauchissb.com.ng,https://bauchissb.com.ng,https://www.bauchissb.com.ng')),
        ),
    )))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
