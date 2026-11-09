<?php

use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\Drivers\GooglePlaces\GooglePlacesGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingStatus;

/*
 * Port geocodingu přes falešný adaptér: všechny čtyři výsledky tak, jak je uvidí volající.
 */

function fakeGeocoding(): FakeGeocoding
{
    config(['geocoding.driver' => 'fake']);
    app()->forgetInstance(Geocoding::class);

    return app(FakeGeocoding::class);
}

function geocodedPlace(string $placeId = 'place-1'): GeocodedPlace
{
    return new GeocodedPlace($placeId, 'Dlouhá 12, 110 00 Praha 1, Česko', 'Dlouhá 12', 'Praha', '110 00', 'Hlavní město Praha', 'CZ', 50.0894, 14.4239);
}

it('jedna jistá adresa vrátí místo s polohou', function () {
    fakeGeocoding()->resolve('Dlouhá 12, Praha', geocodedPlace());

    $result = app(Geocoding::class)->search('Dlouhá 12, Praha');

    expect($result->status)->toBe(GeocodingStatus::Resolved)
        ->and($result->place)->toEqual(geocodedPlace())
        ->and($result->candidates)->toBe([]);
});

it('víc možností nevybírá, vrátí je člověku', function () {
    $candidates = [new AddressCandidate('brno', 'Nová 5, Brno'), new AddressCandidate('kolin', 'Nová 5, Kolín')];
    fakeGeocoding()->offer('Nová 5', ...$candidates);

    $result = app(Geocoding::class)->search('Nová 5');

    expect($result->status)->toBe(GeocodingStatus::Ambiguous)
        ->and($result->place)->toBeNull()
        ->and($result->candidates)->toBe($candidates);
});

it('neznámá adresa není nalezená', function () {
    fakeGeocoding();

    $result = app(Geocoding::class)->search('Neexistující 1');

    expect($result->status)->toBe(GeocodingStatus::NotFound)
        ->and($result->place)->toBeNull()
        ->and($result->candidates)->toBe([]);
});

it('výpadek poskytovatele je výsledek, ne výjimka, a nic neříká o existenci adresy', function () {
    $fake = fakeGeocoding();
    $fake->resolve('Dlouhá 12, Praha', geocodedPlace());
    $fake->unavailable();

    expect(app(Geocoding::class)->search('Dlouhá 12, Praha')->status)->toBe(GeocodingStatus::Unavailable)
        ->and(app(Geocoding::class)->place('place-1')->status)->toBe(GeocodingStatus::Unavailable)
        ->and(app(Geocoding::class)->location('place-1')->status)->toBe(GeocodingStatus::Unavailable);
});

it('adresu předá beze změny a poloha známého místa jde přečíst podle place_id', function () {
    $fake = fakeGeocoding();
    $fake->add(geocodedPlace('vybrane-misto'));

    app(Geocoding::class)->search('  Dlouhá   12 ');
    $location = app(Geocoding::class)->location('vybrane-misto');

    expect($fake->queries())->toBe(['  Dlouhá   12 '])
        ->and([$location->status, $location->latitude, $location->longitude])->toBe([GeocodingStatus::Resolved, 50.0894, 14.4239])
        ->and(app(Geocoding::class)->location('nezname')->status)->toBe(GeocodingStatus::NotFound);
});

it('výchozí ovladač je Google Places a nepadá ani bez nastavení', function () {
    expect(app(Geocoding::class))->toBeInstanceOf(GooglePlacesGeocoding::class);
});
