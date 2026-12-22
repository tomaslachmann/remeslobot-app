<?php

return [
    'payments_enabled' => filter_var(env('SUBSCRIPTION_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // Jedna měsíční cena po pilotu v haléřích bez DPH. Bez rozhodnutí cenu nezobrazujeme.
    'monthly_price' => filter_var(env('SUBSCRIPTION_MONTHLY_PRICE'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
    // HMAC-SHA256 ověřené identity „druh:identifikátor“ klíčem config('app.key').
    'free_pilot_identity' => env('SUBSCRIPTION_FREE_PILOT_IDENTITY'),
];
