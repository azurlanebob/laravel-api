<?php

return [
    'paths' => ['v1/*', 'api/*', 'healthz'],
    'allowed_methods' => ['*'],
    'allowed_origins' => [
        'https://app-uat.azurlane.uk',
        'https://app.azurlane.uk',
        'https://azurlane.uk',
        'http://localhost:5173',
    ],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 3600,
    'supports_credentials' => true,
];
