<?php

/*
 * Registr firem za portem App\Domain\BusinessRegister (#74). Výchozí je ARES; `fake` nikam
 * nevolá a používají ho testy. Odchozí spojení na ares.gov.cz (HTTPS) je nárok na server (#119).
 */

return [
    'driver' => env('BUSINESS_REGISTER_DRIVER', 'ares'),

    // Nejvýš tolik shod vrátí hledání jménem; víc ťukacích možností seznámení nenabídne.
    'search_limit' => (int) env('BUSINESS_REGISTER_SEARCH_LIMIT', 10),

    // Nová živnost (#209): tolik dní od potvrzení ručně řečených údajů s IČO se firma denně znovu hledá v registru.
    'recheck_days' => (int) env('BUSINESS_REGISTER_RECHECK_DAYS', 90),

    'ares' => [
        'base_url' => env('ARES_BASE_URL', 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/'),
        // Sekundy. Hledání běží v požadavku řemeslníka, takže pomalý registr má rychle uvolnit
        // cestu k ručnímu zadání, ne držet spojení.
        'connect_timeout' => (int) env('ARES_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('ARES_TIMEOUT', 5),
    ],
];
