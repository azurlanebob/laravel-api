<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'r2' => [
        'account_id' => env('CLOUDFLARE_R2_ACCOUNT_ID', ''),
        'access_key_id' => env('CLOUDFLARE_R2_ACCESS_KEY_ID', ''),
        'secret_access_key' => env('CLOUDFLARE_R2_SECRET_ACCESS_KEY', ''),
        'bucket' => env('CLOUDFLARE_R2_BUCKET_NAME', 'azurlane-assets'),
        'public_url' => env('CLOUDFLARE_R2_PUBLIC_URL', 'https://cdn.azurlane.uk'),
    ],

    'internal' => [
        'token' => env('INTERNAL_API_TOKEN', ''),
    ],

    'go_chat' => [
        'base_url' => rtrim((string) env('GO_CHAT_INTERNAL_URL', 'http://go-chat:8083'), '/'),
        'timeout' => (int) env('GO_CHAT_TIMEOUT_SEC', 20),
    ],

    'google' => [
        'client_id' => trim((string) env('GOOGLE_CLIENT_ID', '')),
        'jwks_url' => trim((string) env('GOOGLE_JWKS_URL', 'https://www.googleapis.com/oauth2/v3/certs')),
    ],

    'admin' => [
        'allowed_emails' => array_values(array_filter(array_map(
            static fn (string $email): string => mb_strtolower(trim($email)),
            explode(',', (string) env('ADMIN_ALLOWED_EMAILS', '')),
        ))),
        'debug_api_key' => trim((string) env('ADMIN_DEBUG_API_KEY', '')),
    ],

    'auth' => [
        'jwt_secret' => trim((string) env('APP_AUTH_JWT_SECRET', '')),
        'cookie_name' => trim((string) env('APP_AUTH_COOKIE_NAME', 'tw_session')),
        'cookie_domain' => trim((string) env('APP_AUTH_COOKIE_DOMAIN', '')),
        'ttl_days' => max(1, (int) env('APP_AUTH_TTL_DAYS', 14)),
        'max_lifetime_days' => max(1, (int) env('APP_AUTH_MAX_LIFETIME_DAYS', 30)),
    ],

];
