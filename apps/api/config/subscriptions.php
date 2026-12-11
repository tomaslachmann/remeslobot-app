<?php

return [
    // Přepínač plateb předplatného (#318, story #82): v pilotu se v aplikaci neplatí, proto výchozí
    // vypnuto. Dnes podle něj jen přehled účtu (#1630) ukáže řádek platby; zbytek přepínače staví #318.
    'payments_enabled' => (bool) env('SUBSCRIPTION_PAYMENTS_ENABLED', false),
];
