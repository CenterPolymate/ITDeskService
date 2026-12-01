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

    /*
     * LINE OA (Messaging API) และ LIFF สำหรับผูกบัญชี
     * อ่านผ่าน config() เท่านั้น เพื่อให้ทำงานได้หลัง php artisan config:cache
     */
    'line' => [
        'channel_access_token' => env('LINE_BOT_CHANNEL_ACCESS_TOKEN', ''),
        'channel_secret' => env('LINE_BOT_CHANNEL_SECRET', ''),
        'liff_id' => env('LINE_LIFF_ID', ''),
        // Channel ID ของ LINE Login channel ที่ LIFF app สังกัด (ใช้ตรวจสอบ ID Token ตอนผูกบัญชี)
        'login_channel_id' => env('LINE_LOGIN_CHANNEL_ID', ''),
    ],

];
