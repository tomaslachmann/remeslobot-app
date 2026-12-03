<?php

return [
    // Ovladač portu SMS z registru App\Domain\Sms\Drivers: `fake` (výchozí, nikam neposílá, lokálně píše
    // do logu) nebo `vonage` (Messages API, konfigurace v config/vonage.php, #243).
    'driver' => env('SMS_DRIVER', 'fake'),

    // Textový odesílatel SMS s kódem (přihlášení, přijetí nabídky): rozhodnutí zakladatele 12. 11. 2026
    // „Odesílatel „Remeslobot““. Vonage bere písmena a číslice, nejvýš 11 znaků. Jestli ho čeští operátoři
    // doručí, ověří #1039.
    'code_sender' => env('SMS_CODE_SENDER') ?: 'Remeslobot',

    // Časové stropy volání Vonage v sekundách; celek musí být kratší než Dispatcher::STALE_MINUTES.
    'vonage' => [
        'connect_timeout' => (int) env('SMS_VONAGE_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('SMS_VONAGE_TIMEOUT', 15),
    ],
];
