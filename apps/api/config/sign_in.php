<?php

/*
 * Přihlášení (#13). Všechny hodnoty jsou „moje rozhodnutí (implementace)“ a čekají na
 * potvrzení zakladatele (otevřené otázky v PR #161).
 */
return [
    // Kód z SMS jen na mobilní čísla z těchto regionů (ochrana proti SMS pumpingu a prémiovým linkám).
    'sms_regions' => array_values(array_filter(explode(',', (string) env('SIGN_IN_SMS_REGIONS', 'CZ,SK')))),

    'limits' => [
        // Nejvýš tolik SMS s kódem na jedno číslo za 24 hodin.
        'codes_per_phone_per_day' => (int) env('SIGN_IN_CODES_PER_PHONE_PER_DAY', 5),
        // Nejvýš tolik žádostí o kód z jedné IP adresy za hodinu.
        'codes_per_ip_per_hour' => (int) env('SIGN_IN_CODES_PER_IP_PER_HOUR', 10),
        // Globální strop SMS s kódem za den (pojistka rozpočtu).
        'codes_per_day' => (int) env('SIGN_IN_CODES_PER_DAY', 2000),
        // Nejvýš tolik pokusů o přihlášení nebo ověření z jedné IP adresy za minutu.
        'attempts_per_ip_per_minute' => (int) env('SIGN_IN_ATTEMPTS_PER_IP_PER_MINUTE', 20),
    ],

    // Platnost jednorázového nonce pro Apple a Google v sekundách.
    'nonce_seconds' => 600,

    // Za kolik hodin od poslední změny se smaže záznam kódu nebo nonce (ADR 0040).
    'retention_hours' => 24,
];
