<?php

return [
    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],
    'resend' => [
        'key' => env('RESEND_KEY'),
    ],
    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],
    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],
    'raven23_auth' => [
        // Keep disabled until a mail provider and application/deep-link URL are configured.
        'mail_enabled' => (bool) env('RAVEN23_AUTH_MAIL_ENABLED', false),
        'action_url' => env('RAVEN23_AUTH_ACTION_URL', ''),
    ],
    'raven23_push' => [
        // Push stays disabled until the owner configures a Firebase service account in the secret environment.
        'enabled' => (bool) env('RAVEN23_PUSH_ENABLED', false),
        'provider' => env('RAVEN23_PUSH_PROVIDER', 'none'),
        'fcm_project_id' => env('RAVEN23_FCM_PROJECT_ID', ''),
        'fcm_service_account_json' => env('RAVEN23_FCM_SERVICE_ACCOUNT_JSON', ''),
        'dispatch_driver' => env('RAVEN23_PUSH_DISPATCH_DRIVER', 'cloudflare'),
        'cloudflare_queue' => [
            'account_id' => env('RAVEN23_CLOUDFLARE_ACCOUNT_ID', ''),
            'queue_id' => env('RAVEN23_CLOUDFLARE_QUEUE_ID', ''),
            'api_token' => env('RAVEN23_CLOUDFLARE_QUEUE_API_TOKEN', ''),
            'delivery_secret' => env('RAVEN23_CLOUDFLARE_DELIVERY_SECRET', ''),
        ],
    ],
    'raven23' => [
        'public_site_url' => env('RAVEN23_PUBLIC_SITE_URL', 'https://raven23w.github.io'),
        'android_package' => env('RAVEN23_ANDROID_PACKAGE', 'com.m5ham3ds.raven23'),
    ],
    'raven23_playlists' => [
        // Public app links are independent from the API/server hostname.
        'public_url_base' => env('RAVEN23_PUBLIC_PLAYLIST_URL_BASE', 'https://raven23w.github.io/list'),
    ],
    'tmdb' => [
        'api_key' => env('TMDB_API_KEY', ''),
        'base_url' => 'https://api.themoviedb.org/3',
    ],
    'opensubtitles' => [
        'api_key' => env('OPENSUBTITLES_API_KEY', ''),
        'username' => env('OPENSUBTITLES_USERNAME', ''),
        'password' => env('OPENSUBTITLES_PASSWORD', ''),
    ],
    'subsource' => [
        'api_key' => env('SUBSOURCE_API_KEY', ''),
    ],
    'arabicsubs' => [
        'api_key' => env('ARABICSUBS_API_KEY', ''),
        'base_url' => 'https://arabicsubs.com/api/v1',
    ],
    'google' => [
        // Same public Web OAuth client ID used by the Flutter GoogleSignIn client.
        // An empty/missing deployment environment value falls back to this matching client ID.
        'client_id' => env('GOOGLE_CLIENT_ID') ?: '1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com',
    ],
];
