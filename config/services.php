<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'line' => [
        'channel_access_token' => env('LINE_CHANNEL_ACCESS_TOKEN'),
        'test_user_id' => env('LINE_TEST_USER_ID'),
    ],

    'line_login' => [
        'channel_id' => env('LINE_LOGIN_CHANNEL_ID'),
        'channel_secret' => env('LINE_LOGIN_CHANNEL_SECRET'),
        'redirect_uri' => env(
            'LINE_LOGIN_REDIRECT_URI',
            'https://api.dopa-log.com/api/line/callback'
        ),
    ],

    // プッシュ通知。鍵は php artisan push:keys で作る
    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'https://dopa-log.com'),
    ],

    // 自分のGoogleアカウントでSearch Consoleとつなぐための、OAuthクライアント
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI', 'https://api.dopa-log.com/api/search-console/callback'),
        // つなぎ終わったあとに戻る画面
        'return_url' => env('GOOGLE_RETURN_URL', 'https://dopa-log.com/admin/analytics'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        // ドパの会話をサイト全体で1日に何回まで作るか（費用の上限）
        'dopa_talk_daily_limit' => (int) env('DOPA_TALK_DAILY_LIMIT', 50),
        // 自分のドパとの会話を、サイト全体で1日に何回まで返すか（費用の上限）
        'dopa_chat_daily_limit' => (int) env('DOPA_CHAT_DAILY_LIMIT', 300),
    ],
];
