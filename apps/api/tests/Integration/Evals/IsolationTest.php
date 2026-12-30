<?php

use App\Domain\Evals\Running\Isolation\EvalTransport;
use App\Domain\Evals\Running\Isolation\Isolation;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\Drivers\GooglePlaces\GooglePlacesGeocoding;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingStatus;
use App\Domain\Rooms\Channels\Transports;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\NoHolidays;
use Illuminate\Support\Facades\Http;

/*
 * Izolace eval sady platí jen po dobu sady: potom má proces zase svou frontu a skutečné
 * odeslání kanálů, i když sada spadla. Geocoding je po dobu sady falešný, i když má prostředí
 * ovladač Google Places a klíč (#887); skutečné API se tu nevolá, síť drží Http::fake.
 */

/** Prostředí s nastaveným klíčem, jako `apps/api/.env` zakladatele. */
function googlePlacesWithKey(): void
{
    config(['geocoding.driver' => 'google_places', 'geocoding.google_places.api_key' => 'testovaci-klic-places']);
    app()->forgetInstance(Geocoding::class);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['suggestions' => []])]);
}

it('po dobu sady jde všechno do prázdné fronty a kanály nic nepošlou', function () {
    $during = app(Isolation::class)->during(fn () => [config('queue.default'), app(Transports::class)->find('sms')]);

    expect($during[0])->toBe('evals')
        ->and(config('queue.connections.evals.driver'))->toBe('null')
        ->and($during[1])->toBeInstanceOf(EvalTransport::class);
});

it('frontu i skutečné odeslání kanálů vrátí i po pádu sady', function () {
    $queue = config('queue.default');
    $sms = app(Transports::class)->find('sms');

    expect(fn () => app(Isolation::class)->during(fn () => throw new RuntimeException('Sada spadla.')))
        ->toThrow(RuntimeException::class, 'Sada spadla.');

    expect(config('queue.default'))->toBe($queue)
        ->and(app(Transports::class)->find('sms'))->not->toBeInstanceOf(EvalTransport::class)
        ->and(get_class(app(Transports::class)->find('sms')))->toBe(get_class($sms));
});

it('po dobu sady nejde na Google žádný požadavek, ani s ovladačem Google Places a klíčem', function () {
    googlePlacesWithKey();
    // Kontrola: mimo sadu by tohle prostředí na Google volalo.
    app(Geocoding::class)->search('Dlouhá 12, Kolín');
    Http::assertSentCount(1);

    $during = app(Isolation::class)->during(function () {
        $geocoding = app(Geocoding::class);

        return [$geocoding, $geocoding->search('Dlouhá 12, Kolín')->status, $geocoding->place('ChIJ-testovaci')->status];
    });

    expect($during[0])->toBeInstanceOf(FakeGeocoding::class)
        ->and($during[1])->toBe(GeocodingStatus::Unavailable)
        ->and($during[2])->toBe(GeocodingStatus::Unavailable);
    Http::assertSentCount(1);
});

it('po dobu sady nejsou svátky, potom platí zase kalendář aplikace, i po pádu sady', function () {
    $calendar = app(HolidayCalendar::class);

    expect(app(Isolation::class)->during(fn () => app(HolidayCalendar::class)))->toBeInstanceOf(NoHolidays::class)
        ->and(fn () => app(Isolation::class)->during(fn () => throw new RuntimeException('Sada spadla.')))->toThrow(RuntimeException::class)
        ->and(app(HolidayCalendar::class))->toBe($calendar);
});

it('falešný geocoding sady nesdílí nic s fake ovladačem testů', function () {
    $during = app(Isolation::class)->during(fn () => app(Geocoding::class));

    expect($during)->not->toBe(app(FakeGeocoding::class))
        ->and(app(FakeGeocoding::class)->search('Dlouhá 12, Kolín')->status)->toBe(GeocodingStatus::NotFound);
});

it('ovladač z konfigurace vrátí i po pádu sady', function () {
    googlePlacesWithKey();

    expect(fn () => app(Isolation::class)->during(fn () => throw new RuntimeException('Sada spadla.')))
        ->toThrow(RuntimeException::class, 'Sada spadla.');

    expect(app(Geocoding::class))->toBeInstanceOf(GooglePlacesGeocoding::class);
    Http::assertNothingSent();
});
