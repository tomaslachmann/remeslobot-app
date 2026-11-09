<?php

use App\Domain\Geocoding\Drivers\GooglePlaces\GooglePlacesGeocoding;
use App\Domain\Geocoding\GeocodingStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * Adaptér Google Places proti Http::fake se vzorky ve tvaru Places API (New) podle dokumentace
 * Google (tests/Fixtures/GooglePlaces). Skutečné API se nevolá.
 *
 * TODO(#818): po nastavení klíče nahradit vzorky skutečnými odpověďmi bez osobních údajů, hlavně
 * českou adresu s `premise` a vesnici.
 */

const PLACES = 'https://places.googleapis.com/v1/';
const PLACES_KEY = 'testovaci-klic-places';

beforeEach(fn () => config(['geocoding.google_places.api_key' => PLACES_KEY]));

function placesFixture(string $name): mixed
{
    return json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/GooglePlaces/'.$name), true);
}

it('jediný návrh pro neúplný vstup neskončí jako ověřené místo', function () {
    Http::fake([PLACES.'places:autocomplete' => Http::response(placesFixture('autocomplete-one.json'))]);

    $result = app(GooglePlacesGeocoding::class)->search('Dlouhá 1');

    expect($result->status)->toBe(GeocodingStatus::NeedsConfirmation)
        ->and($result->place)->toBeNull()
        ->and(array_map(fn ($candidate) => [$candidate->placeId, $candidate->label], $result->candidates))->toBe([
            ['ChIJ-testovaci-dlouha-12', 'Dlouhá 731/12, 110 00 Praha 1-Staré Město, Česko'],
        ]);
    Http::assertSentCount(1);
});

it('našeptávání dostane adresu beze změny, jazyk a omezení na české adresy', function () {
    Http::fake([PLACES.'places:autocomplete' => Http::response(placesFixture('autocomplete-one.json'))]);

    app(GooglePlacesGeocoding::class)->search('  dlouha 12 praha ');

    Http::assertSent(fn (Request $request) => $request->data() === [
        'input' => '  dlouha 12 praha ',
        'languageCode' => 'cs',
        'regionCode' => 'cz',
        'includedRegionCodes' => ['cz'],
        'includedPrimaryTypes' => ['street_address', 'premise', 'subpremise'],
    ] && $request->header('X-Goog-Api-Key') === [PLACES_KEY]
        && str_contains($request->header('X-Goog-FieldMask')[0], 'suggestions.placePrediction.placeId'));
});

it('potvrzený návrh dá ověřené místo s polohou a částmi adresy', function () {
    Http::fake([PLACES.'places/ChIJ-testovaci-dlouha-12*' => Http::response(placesFixture('details-street.json'))]);

    $result = app(GooglePlacesGeocoding::class)->place('ChIJ-testovaci-dlouha-12');

    expect($result->status)->toBe(GeocodingStatus::Resolved)
        ->and([...(array) $result->place, 'point' => (array) $result->place?->point])->toBe([
            'placeId' => 'ChIJ-testovaci-dlouha-12',
            'address' => 'Dlouhá 731/12, 110 00 Praha 1-Staré Město, Česko',
            'street' => 'Dlouhá 12',
            'city' => 'Praha',
            'postalCode' => '110 00',
            'region' => 'Hlavní město Praha',
            'country' => 'CZ',
            'point' => ['latitude' => 50.0894, 'longitude' => 14.4239],
        ]);
    Http::assertSent(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->header('X-Goog-FieldMask') === ['id,formattedAddress,addressComponents,location']
            && $request->header('X-Goog-Api-Key') === [PLACES_KEY]
            && $query === ['languageCode' => 'cs', 'regionCode' => 'cz'];
    });
});

it('adresa bez ulice vezme číslo z premise a obec ze sublocality', function () {
    Http::fake([PLACES.'places/*' => Http::response(placesFixture('details-village.json'))]);

    $place = app(GooglePlacesGeocoding::class)->place('ChIJ-testovaci-horni-lhota-25')->place;

    expect([$place?->street, $place?->city, $place?->postalCode, $place?->region, $place?->country])
        ->toBe(['25', 'Horní Lhota', '763 23', 'Zlínský kraj', 'CZ']);
});

it('víc návrhů vrátí bez výběru a detail nevolá', function () {
    Http::fake([PLACES.'places:autocomplete' => Http::response(placesFixture('autocomplete-many.json'))]);

    $result = app(GooglePlacesGeocoding::class)->search('Nová 5');

    expect($result->status)->toBe(GeocodingStatus::NeedsConfirmation)
        ->and(array_map(fn ($candidate) => [$candidate->placeId, $candidate->label], $result->candidates))->toBe([
            ['ChIJ-testovaci-nova-5-brno', 'Nová 5, 602 00 Brno, Česko'],
            ['ChIJ-testovaci-nova-5-kolin', 'Nová 5, 280 02 Kolín, Česko'],
        ]);
    Http::assertSentCount(1);
});

it('vadný návrh v odpovědi je nedostupnost, ne tiché nenalezeno ani neúplný výběr', function (array $body) {
    Http::fake([PLACES.'places:autocomplete' => Http::response($body)]);

    expect(app(GooglePlacesGeocoding::class)->search('Nová 5')->status)->toBe(GeocodingStatus::Unavailable);
})->with([
    'prázdná položka' => [['suggestions' => [(object) []]]],
    'jedna platná, jedna vadná' => [['suggestions' => [
        ['placePrediction' => ['placeId' => 'platne', 'text' => ['text' => 'Nová 5, Brno']]],
        ['placePrediction' => ['text' => ['text' => 'Bez place_id']]],
    ]]],
    'návrhy nejsou seznam' => [['suggestions' => 'chyba']],
]);

it('prázdná odpověď Google znamená nenalezeno a prázdný dotaz nic neposílá', function () {
    Http::fake([PLACES.'places:autocomplete' => Http::response(placesFixture('autocomplete-none.json'))]);

    expect(app(GooglePlacesGeocoding::class)->search('Neexistující 1')->status)->toBe(GeocodingStatus::NotFound);
    Http::assertSentCount(1);

    expect(app(GooglePlacesGeocoding::class)->search('   ')->status)->toBe(GeocodingStatus::NotFound);
    Http::assertSentCount(1);
});

it('zastaralé place_id je nenalezeno jen s odpovědí NOT_FOUND od Google', function () {
    Http::fake([PLACES.'places/*' => Http::response(placesFixture('error-not-found.json'), 404)]);

    expect(app(GooglePlacesGeocoding::class)->place('stare-id')->status)->toBe(GeocodingStatus::NotFound);
});

it('404 bez těla Google je nedostupnost', function () {
    Http::fake([PLACES.'places/*' => Http::response('', 404)]);

    expect(app(GooglePlacesGeocoding::class)->place('id')->status)->toBe(GeocodingStatus::Unavailable);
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
    'chyba HTTP klienta' => fn () => fn () => throw new HttpClientException('chyba'),
    'chyba serveru' => fn () => Http::response('', 500),
    'zamítnutý klíč' => fn () => Http::response(placesFixture('error-permission-denied.json'), 403),
    'překročený limit' => fn () => Http::response(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED']], 429),
    'odpověď není JSON' => fn () => Http::response('<html>'),
]);

it('zpráva výjimky se do logu nedostane, nese adresu požadavku s place_id', function () {
    Http::fake([PLACES.'*' => fn () => throw new ConnectionException('cURL error 28 for '.PLACES.'places/tajne-id')]);
    Log::spy();

    app(GooglePlacesGeocoding::class)->place('tajne-id');

    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context = []) => ! str_contains($message.json_encode($context), 'tajne-id'),
    );
});

it('nepovolený požadavek v testech adaptér nezamlčí', function () {
    expect(fn () => app(GooglePlacesGeocoding::class)->place('id'))->toThrow(StrayRequestException::class);
});

it('našeptávání v pořádku a detail selže: návrh zůstane a místo není ověřené', function (mixed $details, GeocodingStatus $expected) {
    Http::fake([
        PLACES.'places:autocomplete' => Http::response(placesFixture('autocomplete-one.json')),
        PLACES.'places/*' => $details,
    ]);
    $geocoding = app(GooglePlacesGeocoding::class);

    $search = $geocoding->search('Dlouhá 12, Praha');
    $place = $geocoding->place($search->candidates[0]->placeId);

    expect($search->status)->toBe(GeocodingStatus::NeedsConfirmation)
        ->and($place->status)->toBe($expected)
        ->and($place->place)->toBeNull();
})->with([
    'chyba serveru' => [fn () => Http::response('', 500), GeocodingStatus::Unavailable],
    'timeout' => [fn () => fn () => throw new ConnectionException('timeout'), GeocodingStatus::Unavailable],
    '404 od Google' => [fn () => Http::response(placesFixture('error-not-found.json'), 404), GeocodingStatus::NotFound],
]);

it('detail bez polohy nebo textu adresy se nevydává za ověřenou adresu', function (string $fixture) {
    Http::fake([PLACES.'places/*' => Http::response(placesFixture($fixture))]);

    expect(app(GooglePlacesGeocoding::class)->place('id')->status)->toBe(GeocodingStatus::Unavailable);
})->with(['details-without-location.json', 'details-without-address.json']);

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
