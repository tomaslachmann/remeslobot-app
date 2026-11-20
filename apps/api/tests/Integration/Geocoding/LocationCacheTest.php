<?php

use App\Domain\Company\Company;
use App\Domain\Geocoding\Drivers\GooglePlaces\CachedLocation;
use App\Domain\Geocoding\Drivers\GooglePlaces\GooglePlacesGeocoding;
use App\Domain\Geocoding\GeocodingStatus;
use App\Domain\Geocoding\PlaceLocation;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Paměť poloh podle podmínek Google (#816): jen place_id a souřadnice, nejvýš 30 dní, po firmách.
 */

uses(CleanDatabase::class);

const CACHED_PLACE = 'ChIJqcrX4JOUC0cR0S8uNLKoI64';

beforeEach(function () {
    config(['geocoding.google_places.api_key' => 'testovaci-klic-places']);
    Http::fake(['https://places.googleapis.com/v1/places/*' => Http::response(json_decode(
        (string) file_get_contents(__DIR__.'/../../Fixtures/GooglePlaces/details-street-premise-wilsonova.json'), true,
    ))]);
});

function locationFor(Company $company): PlaceLocation
{
    return CompanyContext::actingFor($company->id, fn () => app(GooglePlacesGeocoding::class)->location(CACHED_PLACE));
}

function placeFor(Company $company): GeocodingStatus
{
    return CompanyContext::actingFor($company->id, fn () => app(GooglePlacesGeocoding::class)->place(CACHED_PLACE)->status);
}

/** @return list<object> řádky všech firem pohledem vlastníka schématu */
function cachedRows(): array
{
    return DB::connection(Connections::OWNER)->table('geocoded_locations')->orderBy('company_id')->get()->all();
}

it('podruhé vezme polohu z paměti firmy a Google nevolá', function () {
    [$a] = Companies::two();

    $first = locationFor($a);
    $second = locationFor($a);

    expect([$first->status, $first->point?->latitude, $first->point?->longitude])->toBe([GeocodingStatus::Resolved, 50.083927499999994, 14.4344086])
        ->and([$second->status, $second->point?->latitude, $second->point?->longitude])->toBe([GeocodingStatus::Resolved, 50.083927499999994, 14.4344086]);
    Http::assertSentCount(1);
});

it('neukládá text adresy ani dotaz, jen place_id a souřadnice', function () {
    [$a] = Companies::two();

    placeFor($a);

    expect(Schema::getColumnListing('geocoded_locations'))->toEqualCanonicalizing(['company_id', 'place_id', 'latitude', 'longitude', 'expires_at']);
    expect(json_encode(cachedRows()))->not->toContain('Wilsonova');
});

it('poloha se ukládá nejvýš na 28 dní a podle času databáze', function () {
    [$a] = Companies::two();
    // Hodiny aplikace o rok napřed: lhůtu určuje jen databáze.
    $this->travelTo(now()->addYear());

    placeFor($a);

    $days = DB::connection(Connections::OWNER)->selectOne('select extract(epoch from expires_at - now()) / 86400 as days from geocoded_locations')->days;
    // `timestamp(0)` zaokrouhlí `expires_at` na sekundu, proto může být o zlomek sekundy nad 28 dny.
    expect((float) $days)->toBeGreaterThan(27.9)->toBeLessThanOrEqual(28 + 1 / 86400);
});

it('poloha nepřejde k jiné firmě: druhá firma ji nevidí a ptá se Google sama', function () {
    [$a, $b] = Companies::two();

    locationFor($a);
    locationFor($b);

    Http::assertSentCount(2);
    expect(cachedRows())->toHaveCount(2)
        ->and(CompanyContext::run($b->id, fn () => DB::table('geocoded_locations')->where('company_id', $a->id)->count()))->toBe(0);
});

it('prošlá poloha se nepoužije a Google se zeptá znovu', function () {
    [$a] = Companies::two();
    locationFor($a);
    DB::connection(Connections::OWNER)->update("update geocoded_locations set expires_at = now() - interval '1 minute'");

    $location = locationFor($a);
    locationFor($a);

    expect($location->status)->toBe(GeocodingStatus::Resolved);
    // Nová odpověď lhůtu obnovila, takže třetí dotaz už Google nevolá.
    Http::assertSentCount(2);
    expect(DB::connection(Connections::OWNER)->selectOne('select expires_at > now() as valid from geocoded_locations')->valid)->toBeTrue();
});

it('úklid pod retenční rolí smaže prošlé polohy napříč firmami a platné nechá', function () {
    [$a, $b] = Companies::two();
    placeFor($a);
    placeFor($b);
    DB::connection(Connections::OWNER)->update("update geocoded_locations set expires_at = now() - interval '1 minute' where company_id = ?", [$a->id]);

    $this->artisan('model:prune', ['--model' => [CachedLocation::class]])->assertSuccessful();

    expect(array_column(cachedRows(), 'company_id'))->toBe([$b->id]);
});

it('úklid běží každou hodinu', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'CachedLocation'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('25 * * * *');
});

it('aplikace polohy mazat nesmí', function () {
    [$a] = Companies::two();
    placeFor($a);

    expect(fn () => CompanyContext::run($a->id, fn () => DB::table('geocoded_locations')->delete()))
        ->toThrow(QueryException::class);
});

it('bez firmy se nic neukládá a výsledek přesto přijde', function () {
    Companies::two();

    $status = app(GooglePlacesGeocoding::class)->place(CACHED_PLACE)->status;

    expect($status)->toBe(GeocodingStatus::Resolved)->and(cachedRows())->toBe([]);
});

it('bez klíče vrátí polohu z paměti, pokud ji firma má, jinak nedostupné', function () {
    [$a, $b] = Companies::two();
    locationFor($a);
    config(['geocoding.google_places.api_key' => '']);

    expect(locationFor($a)->status)->toBe(GeocodingStatus::Resolved)
        ->and(locationFor($b)->status)->toBe(GeocodingStatus::Unavailable);
});

it('poloha se ukládá pod požadovaným place_id, i když Google vrátí novější', function () {
    [$a] = Companies::two();
    $location = fn () => CompanyContext::actingFor($a->id, fn () => app(GooglePlacesGeocoding::class)->location('stare-id'));

    $location();
    $location();

    Http::assertSentCount(1);
    expect(array_column(cachedRows(), 'place_id'))->toBe(['stare-id']);
});

it('selhání paměti nezahodí odpověď Google a do logu nejde place_id', function () {
    [$a] = Companies::two();
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table geocoded_locations rename to geocoded_locations_off');
    Log::spy();

    try {
        $location = locationFor($a);
    } finally {
        $owner->statement('alter table geocoded_locations_off rename to geocoded_locations');
    }

    expect($location->status)->toBe(GeocodingStatus::Resolved);
    Log::shouldHaveReceived('warning')->twice()->withArgs(
        fn (string $message, array $context) => ! str_contains($message.json_encode($context), CACHED_PLACE),
    );
});
