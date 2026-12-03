<?php

/*
 * Aplikace Vonage (#1033, #17): jedna aplikace obslouží hlas (`voice`, #250) i Messages API
 * (SMS), každá strana ji má ve svém `.env`. Hodnoty jsou jen v gitignorovaném `apps/api/.env`.
 */
return [
    // ID aplikace Vonage a její soukromý klíč pro JWT (RS256) volání API. Klíč je PEM zakódovaný
    // do base64 na jeden řádek (moje rozhodnutí #1033: obejde se bez souboru na serveru).
    // Používá ho ovladač SMS `vonage` (#243).
    'application_id' => env('VONAGE_APPLICATION_ID'),
    'private_key' => env('VONAGE_PRIVATE_KEY_BASE64'),

    // Tajemství podpisu webhooků (signature secret účtu). Bez něj webhooky Vonage nic nepřijmou.
    'signature_secret' => env('VONAGE_SIGNATURE_SECRET'),

    // Základ API; EU endpoint drží data v EU (#17). Že s aplikací funguje, ověří zakladatel (#37).
    'api_url' => env('VONAGE_API_URL') ?: 'https://api-eu.vonage.com',

    // Do zprovoznění funkcionality jedno číslo parťáka (E.164) a firma, které patří.
    // TODO(#17): nákup a přidělování čísel firmám přes API.
    'assistant_number' => [
        'number' => env('VONAGE_ASSISTANT_NUMBER'),
        'company_id' => env('VONAGE_ASSISTANT_NUMBER_COMPANY_ID'),
    ],
];
