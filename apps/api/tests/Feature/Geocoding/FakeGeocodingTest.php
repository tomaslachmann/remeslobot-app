<?php

use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\Drivers\GeocodingDrivers;
use App\Domain\Geocoding\Drivers\GooglePlaces\GooglePlacesGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingStatus;
use App\Domain\Location\GeoPoint;

/*
 * Port geocodingu přes falešný adaptér: všechny čtyři výsledky tak, jak je uvidí volající.
 */

function geocodedPlace(string $placeId = 'place-1'): GeocodedPlace
{
    return new GeocodedPlace($placeId, 'Dlouhá 12, 110 00 Praha 1, Česko', 'Dlouhá 12', 'Praha', '110 00', 'Hlavní město Praha', 'CZ', new GeoPoint(50.0894, 14.4239));
}

it('potvrzený návrh je ověřené místo s polohou', function () {
    app(FakeGeocoding::class)->add(geocodedPlace());

    $result = app(Geocoding::class)->place('place-1');

    expect($result->status)->toBe(GeocodingStatus::Resolved)
        ->and($result->place)->toEqual(geocodedPlace())
        ->and($result->candidates)->toBe([]);
});

it('návrhy nevybírá a vrátí i jediný', function (array $candidates) {
    app(FakeGeocoding::class)->offer('Nová 5', ...$candidates);

    $result = app(Geocoding::class)->search('Nová 5');

    expect($result->status)->toBe(GeocodingStatus::NeedsConfirmation)
        ->and($result->place)->toBeNull()
        ->and($result->candidates)->toBe($candidates);
})->with([
    'jeden' => [[new AddressCandidate('brno', 'Nová 5, Brno')]],
    'víc' => [[new AddressCandidate('brno', 'Nová 5, Brno'), new AddressCandidate('kolin', 'Nová 5, Kolín')]],
]);

it('neznámá adresa není nalezená', function () {
    $result = app(Geocoding::class)->search('Neexistující 1');

    expect($result->status)->toBe(GeocodingStatus::NotFound)
        ->and($result->place)->toBeNull()
        ->and($result->candidates)->toBe([]);
});

it('výpadek poskytovatele je výsledek, ne výjimka, a nic neříká o existenci adresy', function () {
    $fake = app(FakeGeocoding::class);
    $fake->add(geocodedPlace());
    $fake->unavailable();

    expect(app(Geocoding::class)->search('Dlouhá 12, Praha')->status)->toBe(GeocodingStatus::Unavailable)
        ->and(app(Geocoding::class)->place('place-1')->status)->toBe(GeocodingStatus::Unavailable)
        ->and(app(Geocoding::class)->location('place-1')->status)->toBe(GeocodingStatus::Unavailable);
});

it('adresu předá beze změny a poloha známého místa jde přečíst podle place_id', function () {
    $fake = app(FakeGeocoding::class);
    $fake->add(geocodedPlace('vybrane-misto'));

    app(Geocoding::class)->search('  Dlouhá   12 ');
    $location = app(Geocoding::class)->location('vybrane-misto');

    expect($fake->queries())->toBe(['  Dlouhá   12 '])
        ->and([$location->status, $location->point?->latitude, $location->point?->longitude])->toBe([GeocodingStatus::Resolved, 50.0894, 14.4239])
        ->and(app(Geocoding::class)->location('nezname')->status)->toBe(GeocodingStatus::NotFound);
});

it('bez nastavení je výchozí ovladač Google Places', function () {
    $previous = [getenv('GEOCODING_DRIVER'), $_ENV['GEOCODING_DRIVER'] ?? null, $_SERVER['GEOCODING_DRIVER'] ?? null];
    putenv('GEOCODING_DRIVER=');
    $_ENV['GEOCODING_DRIVER'] = '';
    $_SERVER['GEOCODING_DRIVER'] = '';

    try {
        $config = require config_path('geocoding.php');
    } finally {
        putenv('GEOCODING_DRIVER='.(string) $previous[0]);
        $_ENV['GEOCODING_DRIVER'] = $previous[1];
        $_SERVER['GEOCODING_DRIVER'] = $previous[2];
    }

    expect($config['driver'])->toBe('google_places')
        ->and(app(GeocodingDrivers::class)->get($config['driver']))->toBeInstanceOf(GooglePlacesGeocoding::class);
});
