<?php

/*
 * Trasy za portem App\Domain\Routing (#817). Výchozí je vlastní OSRM s mapou ČR; `fake` nikam
 * nevolá a používají ho testy. Bez spuštěné služby `osrm` (profil `routing` v docker-compose)
 * je výsledek `unavailable`, aplikace běží dál.
 */

return [
    'driver' => env('ROUTING_DRIVER', 'osrm'),

    // Sekundy, po které se u volných oken zjišťují polohy míst pro dojezdy; pak se další místo už
    // neptá a jeho dojezd zůstane neznámý. Zjišťuje se uprostřed rozhovoru se zákazníkem.
    'travel_lookup_budget' => (int) env('ROUTING_TRAVEL_LOOKUP_BUDGET', 4),

    'osrm' => [
        'base_url' => env('OSRM_BASE_URL', 'http://osrm:5000'),
        // Sekundy. Hodnoty převzaté ze starého stacku.
        'connect_timeout' => (int) env('OSRM_CONNECT_TIMEOUT', 2),
        'timeout' => (int) env('OSRM_TIMEOUT', 8),
        // Bod dál od silnice v mapě ČR nemá trasu. Radši se Bára zeptá, než aby čas platil pro
        // jiné místo. Hranicí prochází pásmo, které extrakt Geofabriku přesahuje.
        'snap_radius_meters' => (int) env('OSRM_SNAP_RADIUS_METERS', 2000),
    ],
];
