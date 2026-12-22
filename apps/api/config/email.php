<?php

return [
    // Ovladač portu e-mailu z registru App\Domain\Email\Drivers (#244): `fake` (výchozí, nikam neposílá, lokálně
    // píše do logu) nebo `ses` (Amazon SES, SESv2 SendEmail, #2005).
    'driver' => env('EMAIL_DRIVER', 'fake'),

    // Odesílatel systémových e-mailů bez firmy (kód k ověření e-mailu, #210). Bez vlastní adresy se použije adresa SES,
    // bez ní smyšlená, která nikam nevede (falešný ovladač). Skutečné odesílání přijde s #490.
    'system_from' => env('EMAIL_SYSTEM_FROM') ?: (env('SES_FROM_ADDRESS') ?: 'asistent@remeslobot.invalid'),

    // Příjem e-mailu (#242): poskytovatel z registru App\Domain\Email\Inbound\Providers (`fake`: jen `local` a `testing`,
    // podpis tajemstvím níž, bez něj nepřijme nic) a doména adres parťáka `{slug firmy}@{doména}`: subdoména, ne hlavní doména
    // (rozhodnutí zakladatele 22. 12. 2026), ať příjem nepřesměruje běžnou poštu Remeslobota. Přesný název určí při
    // nastavení DNS (#119).
    'inbound' => [
        'provider' => env('EMAIL_INBOUND_PROVIDER') ?: 'fake',
        'domain' => env('EMAIL_INBOUND_DOMAIN') ?: 'posta.remeslobot.cz',
        'fake_secret' => env('EMAIL_INBOUND_FAKE_SECRET'),
    ],

    // Předmět volné zprávy (#2006, zakladatel 14. 12. 2026: „predmet ma byt predmet emailu“): krátké shrnutí těla od modelu
    // přes port App\Domain\Ai, samostatné volání bez nástrojů. Vypnuté = předmět bez modelu (testy ho vypínají, ať odeslání
    // nespotřebuje odpovědi připravené pro tah; testy předmětu ho zapnou). Prázdný model = `ai.model` (Haiku), přemýšlení
    // a úsilí jako čtení účtenky: shrnutí, ne úvaha. Kombinaci, kterou model neumí, odmítne start aplikace. Volání (nejvýš
    // `ai.<ovladač>.timeout`) a SES dohromady musí být kratší než Dispatcher::STALE_MINUTES.
    'subject' => [
        'write' => (bool) env('EMAIL_SUBJECT_WRITE', true),
        'model' => env('EMAIL_SUBJECT_MODEL') ?: null,
        'thinking' => env('EMAIL_SUBJECT_THINKING') ?: 'minimal',
        'effort' => env('EMAIL_SUBJECT_EFFORT') ?: 'low',
    ],

    // Amazon SES (#2005): oblast (rozhodnutí zakladatele 5. 11. 2026 „Amazon SES ve Frankfurtu“), přístupové údaje
    // uživatele IAM jen s ses:SendEmail, konfigurační sada, která publikuje události do SES_EVENTS_TOPIC_ARN (#1594),
    // a adresa odesílatele z ověřené domény (#490). Bez kteréhokoli z nich ovladač nedoručuje a kanál se nenabídne.
    'ses' => [
        'region' => env('SES_REGION', 'eu-central-1'),
        'key' => env('SES_ACCESS_KEY_ID'),
        'secret' => env('SES_SECRET_ACCESS_KEY'),
        'configuration_set' => env('SES_CONFIGURATION_SET'),
        // TODO(#242): adresa Báry podle firmy přijde s příjmem e-mailu; zatím jedna pro všechny firmy.
        'from' => env('SES_FROM_ADDRESS'),
        // Časové stropy volání SES v sekundách (nečinnost, celé volání); celek musí být kratší než Dispatcher::STALE_MINUTES.
        'timeout' => (float) env('SES_TIMEOUT', 5),
        'max_duration' => (float) env('SES_MAX_DURATION', 15),
    ],
];
