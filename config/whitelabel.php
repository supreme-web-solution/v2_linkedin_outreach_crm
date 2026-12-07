<?php

return [

    // Extra hostnames that are the platform itself (APP_URL's host is always included).
    'app_hosts' => array_values(array_filter(array_map(
        fn (string $host) => strtolower(trim($host)),
        explode(',', (string) env('WHITELABEL_APP_HOSTS', ''))
    ))),

    // What customers point their CNAME at, e.g. connect.example.com.
    'cname_target' => strtolower((string) env('WHITELABEL_CNAME_TARGET', '')),

    // Domains nobody may claim, including all their subdomains.
    'reserved_domains' => array_values(array_filter(array_map(
        fn (string $domain) => strtolower(trim($domain)),
        explode(',', (string) env('WHITELABEL_RESERVED_DOMAINS', ''))
    ))),

    // Refuse requests for hostnames we do not know. Unset: on in production once custom domains are set up.
    'strict_hosts' => env('WHITELABEL_STRICT_HOSTS'),

    'cloudflare' => [
        'api_token' => env('CLOUDFLARE_API_TOKEN'),
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
    ],

];
