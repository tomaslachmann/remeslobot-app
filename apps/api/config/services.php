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
        // ARN tématu SNS, kam konfigurační sada SES publikuje události e-mailů (#1594; doručení, vrácení,
        // stížnost, odmítnutí). Webhook přijme jen podepsanou zprávu tohoto tématu; bez něj nepřijme nic.
        // Téma a konfigurační sadu zakládá zakladatel s účtem SES (#490).
        'events_topic_arn' => env('SES_EVENTS_TOPIC_ARN'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Přihlášení přes Apple a Google (#13): ID aplikací, pro které smí být ID token vydaný,
    // čárkou oddělené (bundle ID u Apple; OAuth klienti iOS, Androidu a webu u Google).
    // Prázdný seznam přihlášení přes poskytovatele vypne.
    'apple' => [
        'client_ids' => array_values(array_filter(explode(',', (string) env('APPLE_CLIENT_IDS', '')))),
        // Zrušení přihlášení u Applu při výmazu účtu (#1627): ID týmu, ID klíče „Sign in with Apple“ a jeho soubor .p8
        // v base64. TODO(#1627): zakládá zakladatel; dokud některý údaj chybí, token se neukládá, není co rušit a provoz dostane kritický záznam.
        'team_id' => env('APPLE_SIGN_IN_TEAM_ID'),
        'key_id' => env('APPLE_SIGN_IN_KEY_ID'),
        'private_key' => env('APPLE_SIGN_IN_PRIVATE_KEY_BASE64'),
    ],

    'google' => [
        'client_ids' => array_values(array_filter(explode(',', (string) env('GOOGLE_CLIENT_IDS', '')))),
    ],

    'voice' => [
        // Tajemství výkazu řeči, jde v hlavičce (#2446).
        'spend_secret' => env('VOICE_SPEND_SECRET'),
        // Klíč podpisu požadavků telefonu, sám se neposílá (#255).
        'request_secret' => env('VOICE_REQUEST_SECRET'),
    ],

    // Gateway (ADR 0034): interní adresa, na kterou API předává stream do aplikace řemeslníka
    // (#219), a sdílené tajemství toho požadavku. Bez adresy se nestreamuje, aplikace dočte rozhovor.
    'gateway' => [
        'url' => env('GATEWAY_URL'),
        'secret' => env('GATEWAY_RELAY_SECRET'),
        'storefront_url' => env('STOREFRONT_GATEWAY_URL'),
    ],

];
