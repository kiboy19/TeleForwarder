<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Reverse Proxies
    |--------------------------------------------------------------------------
    |
    | Stored in config so `php artisan config:cache` preserves TRUSTED_PROXIES
    | cleanly behind the Caddy edge proxy on Docker `edge_net`.
    |
    */
    'proxies' => env('TRUSTED_PROXIES', '*'),
];
