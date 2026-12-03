<?php

// Cross-origin requests: only the device and sync APIs, never with cookies (devices use bearer tokens and signatures).
// CORS_ALLOWED_ORIGINS: comma-separated origins of the scanner app when it is served from another address than the API
// (e.g. the venue's scanner site); empty or * allows any origin.
$origins = array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', '*')))));

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $origins ?: ['*'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 3600,
    'supports_credentials' => false,
];
