<?php

return [
    // Ovladač portu e-mailu z registru App\Domain\Email\Drivers (#244): `fake` (výchozí, nikam neposílá, lokálně
    // píše do logu) nebo `ses` (Amazon SES, SESv2 SendEmail, #2005).
    'driver' => env('EMAIL_DRIVER', 'fake'),

    // Předmět každého e-mailu, zatím jeden neutrální; podoba e-mailu (předmět podle zprávy, podpis) je #2006.
    'subject' => 'Nová zpráva',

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
