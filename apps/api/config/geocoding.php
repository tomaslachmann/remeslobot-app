<?php

/*
 * Geocoding za portem App\Domain\Geocoding (#816). Výchozí je Google Places; bez klíče se služba
 * chová jako nedostupná. Klíč nastavuje zakladatel. Odchozí spojení na places.googleapis.com
 * (HTTPS) je nárok na server (#119).
 */

return [
    'driver' => env('GEOCODING_DRIVER') ?: 'google_places',

    'google_places' => [
        'api_key' => env('GOOGLE_PLACES_API_KEY', ''),
        'base_url' => 'https://places.googleapis.com/v1/',
        'language' => 'cs',
        'region' => 'cz',
        // Sekundy. Hledání běží uprostřed domluvy, pomalá odpověď nemá držet Báru ani spojení.
        'connect_timeout' => 3,
        'timeout' => 6,
        // Google dovoluje souřadnice nejvýš 30 po sobě jdoucích kalendářních dnů. 28 dní nechává
        // rezervu na načatý první den i na výpadek hodinového úklidu.
        'location_ttl_days' => 28,
    ],
];
