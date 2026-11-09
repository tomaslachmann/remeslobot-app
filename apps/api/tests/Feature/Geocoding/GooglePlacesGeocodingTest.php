<?php

use App\Domain\Geocoding\Drivers\GooglePlaces\GooglePlacesGeocoding;
use App\Domain\Geocoding\GeocodingStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * Adaptér Google Places proti Http::fake se vzorky ve tvaru Places API (New) podle dokumentace
 * Google (tests/Fixtures/GooglePlaces). Skutečné API se nevolá.
 */

const PLACES = 'https://places.googleapis.com/v1/';
const PLACES_KEY = 'testovaci-klic-places';

beforeEach(fn () => config(['geocoding.google_places.api_key' => PLACES_KEY]));

function placesFixture(string $name): mixed
{
    return json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/GooglePlaces/'.$name), true);
}

it('jedna shoda dá ověřené místo s polohou a částmi adresy; relace spojí našeptávání s detailem', function () {
    Http::fake([
        PLACES.'places:autocomplete' => Http::response(placesFixture('autocomplete-one.json')),
        PLACES.'places/ChIJ-testovaci-dlouha-12*' => Http::response(placesFixture('details-street.json')),
    ]);

    $result = app(GooglePlacesGeocoding::class)->search('  dlouha 12 praha ');

    expect($result->status)->toBe(GeocodingStatus::Resolved)
        ->and((array) $result->place)->toBe([
            'placeId' => 'ChIJ-testovaci-dlouha-12',
            'address' => 'Dlouhá 731/12, 110 00 Praha 1-Staré Město, Česko',
            'street' => 'Dlouhá 12',
            'city' => 'Praha',
            'postalCode' => '110 00',
            'region' => 'Hlavní město Praha',
            'country' => 'CZ',
            'latitude' => 50.0894,
            'longitude' => 14.4239,
        ]);

    $sent = Http::recorded()->map(fn (array $pair) => $pair[0])->values();
    /** @var Request $autocomplete */
    $autocomplete = $sent[0];
    /** @var Request $details */
    $details = $sent[1];
    expect($autocomplete->data())->toMatchArray([
        'input' => '  dlouha 12 praha ',
        'languageCode' => 'cs',
        'regionCode' => 'cz',
        'includedRegionCodes' => ['cz'],
        'includedPrimaryTypes' => ['street_address', 'premise', 'subpremise'],
    ])
        ->and($autocomplete->header('X-Goog-Api-Key'))->toBe([PLACES_KEY])
        ->and($autocomplete->header('X-Goog-FieldMask')[0])->toContain('suggestions.placePrediction.placeId')
        ->and($details->header('X-Goog-FieldMask'))->toBe(['id,formattedAddress,addressComponents,location']);
    parse_str((string) parse_url($details->url(), PHP_URL_QUERY), $query);
    expect($query['sessionToken'])->toBe($autocomplete->data()['sessionToken'])
        ->and($query['languageCode'])->toBe('cs');
});

it('adresa bez ulice vezme číslo z premise a obec ze sublocality', function () {
    Http::fake([PLACES.'places/*' => Http::response(placesFixture('details-village.json'))]);

    $place = app(GooglePlacesGeocoding::class)->place('ChIJ-testovaci-horni-lhota-25')->place;

    expect([$place?->street, $place?->city, $place?->postalCode, $place?->region, $place?->country])
        ->toBe(['25', 'Horní Lhota', '763 23', 'Zlínský kraj', 'CZ']);
});

it('víc shod vrátí jako možnosti, přeskočí neúplné a detail nevolá', function () {
    Http::fake([PLACES.'places:autocomplete' => Http::response(placesFixture('autocomplete-many.json'))]);

    $result = app(GooglePlacesGeocoding::class)->search('Nová 5');

    expect($result->status)->toBe(GeocodingStatus::Ambiguous)
        ->and(array_map(fn ($candidate) => [$candidate->placeId, $candidate->label], $result->candidates))->toBe([
            ['ChIJ-testovaci-nova-5-brno', 'Nová 5, 602 00 Brno, Česko'],
            ['ChIJ-testovaci-nova-5-kolin', 'Nová 5, 280 02 Kolín, Česko'],
        ]);
    Http::assertSentCount(1);
});

it('prázdná odpověď Google znamená nenalezeno a prázdný dotaz nic neposílá', function () {
    Http::fake([PLACES.'places:autocomplete' => Http::response(placesFixture('autocomplete-none.json'))]);

    expect(app(GooglePlacesGeocoding::class)->search('Neexistující 1')->status)->toBe(GeocodingStatus::NotFound);
    Http::assertSentCount(1);

    expect(app(GooglePlacesGeocoding::class)->search('   ')->status)->toBe(GeocodingStatus::NotFound);
    Http::assertSentCount(1);
});

it('zastaralé place_id je nenalezeno', function () {
    Http::fake([PLACES.'places/*' => Http::response(placesFixture('error-not-found.json'), 404)]);

    expect(app(GooglePlacesGeocoding::class)->place('stare-id')->status)->toBe(GeocodingStatus::NotFound);
});

it('bez klíče je služba nedostupná a nic neodešle', function () {
    config(['geocoding.google_places.api_key' => '']);
    Http::fake();

    $geocoding = app(GooglePlacesGeocoding::class);

    expect($geocoding->search('Dlouhá 12, Praha')->status)->toBe(GeocodingStatus::Unavailable)
        ->and($geocoding->place('id')->status)->toBe(GeocodingStatus::Unavailable)
        ->and($geocoding->location('id')->status)->toBe(GeocodingStatus::Unavailable);
    Http::assertNothingSent();
});

it('výpadek, chyba i nečekaná odpověď jsou nedostupnost, ne výjimka', function (mixed $response) {
    Http::fake([PLACES.'*' => $response]);

    $geocoding = app(GooglePlacesGeocoding::class);

    expect($geocoding->search('Dlouhá 12, Praha')->status)->toBe(GeocodingStatus::Unavailable)
        ->and($geocoding->place('id')->status)->toBe(GeocodingStatus::Unavailable);
})->with([
    'timeout' => fn () => fn () => throw new ConnectionException('timeout'),
    'chyba serveru' => fn () => Http::response('', 500),
    'zamítnutý klíč' => fn () => Http::response(placesFixture('error-permission-denied.json'), 403),
    'překročený limit' => fn () => Http::response(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED']], 429),
    'odpověď není JSON' => fn () => Http::response('<html>'),
]);

it('detail bez polohy se nevydává za ověřenou adresu', function () {
    Http::fake([PLACES.'places/*' => Http::response(placesFixture('details-without-location.json'))]);

    expect(app(GooglePlacesGeocoding::class)->place('id')->status)->toBe(GeocodingStatus::Unavailable);
});

it('place_id se do adresy požadavku vloží zakódované', function () {
    Http::fake([PLACES.'places/*' => Http::response(placesFixture('details-village.json'))]);

    app(GooglePlacesGeocoding::class)->place('../v1/jine?x=1');

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), PLACES.'places/..%2Fv1%2Fjine%3Fx%3D1'));
});

it('do logu nejde adresa ani klíč, jen stav a kód chyby', function () {
    Http::fake([PLACES.'places:autocomplete' => Http::response(placesFixture('error-permission-denied.json'), 403)]);
    Log::spy();

    app(GooglePlacesGeocoding::class)->search('Dlouhá 12, Praha');

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
        $logged = $message.json_encode($context);

        return $context === ['status' => 403, 'code' => 'PERMISSION_DENIED']
            && ! str_contains($logged, 'Dlouhá') && ! str_contains($logged, PLACES_KEY);
    });
});
