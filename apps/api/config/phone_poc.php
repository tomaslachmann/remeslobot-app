<?php

// Spike #1006 (dočasné, do `main` nepatří): nastavení hovoru, ve kterém přemýšlí model hlasové vrstvy.
// Jména modulů (režim, subjekt, kanál, nástroje psané odpovědi) jsou tady, ne v jádru domény.
return [
    // Firma, za kterou PoC hlasu volá naše nástroje. Bez ní endpointy vrací 404.
    'company_id' => env('PHONE_POC_COMPANY_ID'),
    // Hranice volání nástrojů jsou hranice tohoto režimu tahu.
    'mode' => 'customer',
    'subject' => 'room',
    'channel' => 'phone',
    // Důvod předání řemeslníkovi, když v hovoru neprojde kontrolou vět ani opravná odpověď.
    'handoff_reason' => 'no_customer_reply',
    // Nástroje, kterými psaný tah odpovídá nebo mlčí; v hovoru mluví model sám.
    'written_only_tools' => ['reply_customer', 'skip_customer_reply'],
];
