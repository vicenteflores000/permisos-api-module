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

    'sharepoint' => [
        'driver' => env('PERMISOS_STORAGE_DRIVER', 'local'),
        'tenant_id' => env('SHAREPOINT_TENANT_ID', env('AZURE_TENANT_ID', '')),
        'client_id' => env('SHAREPOINT_CLIENT_ID', env('AZURE_CLIENT_ID', '')),
        'client_secret' => env('SHAREPOINT_CLIENT_SECRET', env('AZURE_CLIENT_SECRET', '')),
        'site_hostname' => env('SHAREPOINT_SITE_HOSTNAME', 'mdonihue.sharepoint.com'),
        'site_path' => env('SHAREPOINT_SITE_PATH', '/sites/ArchivosSalud'),
        'drive_id' => env('SHAREPOINT_DRIVE_ID', ''),
        'root_folder' => env('SHAREPOINT_ROOT_FOLDER', 'Permisos'),
        'chunk_size_bytes' => (int) env('SHAREPOINT_CHUNK_SIZE_BYTES', 320 * 1024 * 4),
    ],

];
