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

    'server_endpoint' => env('SERVER_ENDPOINT', ''),

    // payment gateway service -- terpisah dari sudobridge (SERVER_ENDPOINT), service Go
    // sendiri di folder dev/sudopayment/, defaultnya port 98 (sudobridge pakai 99).
    'payment_gateway_endpoint' => env('PAYMENT_GATEWAY_ENDPOINT', ''),

    // dipakai semua call Http:: ke SERVER_ENDPOINT/PAYMENT_GATEWAY_ENDPOINT (lihat withOptions
    // di masing-masing call site) -- default true (verify normal). Set HTTP_VERIFY_SSL=false
    // di .env KALAU endpoint-nya https tapi certificate-nya self-signed/internal (bukan dari CA
    // publik), biar curl gak error "SSL certificate problem". JANGAN dimatiin kalau endpoint-nya
    // beneran diakses lewat internet publik pakai certificate biasa -- verify=false artinya MITM
    // gak kedeteksi sama sekali.
    'http_verify_ssl' => filter_var(env('HTTP_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),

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

];
