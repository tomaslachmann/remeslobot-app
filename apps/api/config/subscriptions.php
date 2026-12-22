<?php

return [
    // Prázdná hodnota = vypnuto. Neplatná je null a zastaví start (PaymentSettings::enabled()).
    'payments_enabled' => filter_var(env('SUBSCRIPTION_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
    // Jedna měsíční cena po pilotu v haléřích bez DPH. Při zapnutí povinná.
    'monthly_price' => env('SUBSCRIPTION_MONTHLY_PRICE'),
    // HMAC-SHA256 ověřené identity „druh:identifikátor“ klíčem config('app.key').
    'free_pilot_identity' => env('SUBSCRIPTION_FREE_PILOT_IDENTITY'),
    // Tajemství podpisu webhooku fake poskytovatele plateb (#319), jen pro testy a vývoj. Prázdné = žádný jeho webhook neprojde; v produkci fake není.
    'fake_gateway_secret' => env('SUBSCRIPTION_FAKE_GATEWAY_SECRET'),
];
