<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Location\GeoPoint;
use App\Domain\Rooms\Room;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\DrivingRoute;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;

/*
 * `list_free_slots` s dojezdy (#143): okna jsou zkrácená o cestu od termínu před oknem a k termínu
 * po něm; co zjistit nejde, kód nehádá a řekne to. „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba
 * 8–16, zaměření hodina. Zákazník bydlí v Praze; řemeslník má ve středu 11. 11. zaměření 9–10
 * u prvního jiného zákazníka a 13–14 u druhého. Podle kalendáře jsou okna 8–9, 10–13 a 14–16.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

const TRAVEL_CALENDAR_WINDOWS = [['08:00', '09:00'], ['10:00', '13:00'], ['14:00', '16:00']];

/** Zakázka scény dostane ověřené místo `$placeId` s polohou `$point`. */
function travelSite(Appointments $scene, string $placeId, GeoPoint $point): GeoPoint
{
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($scene->jobId, "Adresa {$placeId}", offeredPlaceIds: [$placeId])));
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($scene->jobId, null, $placeId)));
    app(FakeGeocoding::class)->add(new GeocodedPlace($placeId, "Adresa {$placeId}", null, null, null, null, 'CZ', $point));

    return $point;
}

/**
 * Scéna dne: zákazník v Praze, jiný zákazník se zaměřením 9–10 na místě `$morning`, další 13–14 v Plzni.
 * Místo bez polohy (`null`) nechá zakázku bez adresy.
 *
 * @return array{Appointments, GeoPoint, GeoPoint|null, GeoPoint} scéna a polohy zákazníka, ranního a odpoledního termínu
 */
function travelDay(?GeoPoint $morning, bool $customerHasSite = true): array
{
    $scene = Appointments::scene();
    $prague = new GeoPoint(50.0875, 14.4213);
    if ($customerHasSite) {
        travelSite($scene, 'place-prague', $prague);
    }
    $first = $scene->otherCustomer('602111222');
    if ($morning !== null) {
        travelSite($first, 'place-morning', $morning);
    }
    $first->agreed(Appointments::slot('2026-11-11 09:00'));
    $second = $scene->otherCustomer('602333444');
    $pilsen = travelSite($second, 'place-pilsen', new GeoPoint(49.7384, 13.3736));
    $second->agreed(Appointments::slot('2026-11-11 13:00'));

    return [$scene, $prague, $morning, $pilsen];
}

/** @return array{travel: string, windows: list<array{string, string}>} věta o cestě a okna středy jako místní hodiny */
function travelWednesday(Appointments $scene): array
{
    RecordingDecision::forget();
    FakeModel::swap([Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11'], id: 'call_travel'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($scene->company, (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id')));
    $outcome = RecordingDecision::output('call_travel');
    expect($outcome->isError)->toBeFalse();
    $body = json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR)['body'];

    return [
        'travel' => $body['travel'],
        'windows' => array_map(fn (array $window) => [substr($window['starts_at'], 11, 5), substr($window['ends_at'], 11, 5)], $body['windows']),
    ];
}

it('dvě zakázky v jiných městech: okno začne, až řemeslník dojede, a skončí, aby stihl další', function () {
    [$scene, $prague, $brno, $pilsen] = travelDay(new GeoPoint(49.1951, 16.6068));
    $routing = app(FakeRouting::class);
    // 50 minut a sekunda se zaokrouhlí nahoru na 51 minut.
    $routing->answer($brno, $prague, DrivingRoute::found(3001, 205000));
    $routing->answer($prague, $brno, DrivingRoute::found(7200, 205000));
    $routing->answer($prague, $pilsen, DrivingRoute::found(3600, 93000));
    $routing->answer($pilsen, $prague, DrivingRoute::found(3600, 93000));

    $result = travelWednesday($scene);

    // 8–9 vypadne (do Brna na devátou by musel vyjet v sedm), 10–13 se zúží z obou stran, 14–16 zepředu.
    expect($result['windows'])->toBe([['10:51', '12:00'], ['15:00', '16:00']])
        ->and($result['travel'])->toBe(FreeSlotsTool::TRAVEL['counted'])
        ->and($routing->matrixQueries())->toHaveCount(1)
        ->and($routing->queries())->toBe([]);
});

it('okno, do kterého se po cestě zaměření nevejde, vypadne', function () {
    [$scene, $prague, $brno, $pilsen] = travelDay(new GeoPoint(49.1951, 16.6068));
    $routing = app(FakeRouting::class);
    $routing->answer($brno, $prague, DrivingRoute::found(7200, 205000));
    $routing->answer($prague, $brno, DrivingRoute::found(60, 1000));
    $routing->answer($prague, $pilsen, DrivingRoute::found(60, 1000));
    $routing->answer($pilsen, $prague, DrivingRoute::found(3660, 93000));

    // 10–13 po dvou hodinách cesty zbude 12:00–12:59, 14–16 po 61 minutách 15:01–16:00: hodina se nevejde.
    expect(travelWednesday($scene)['windows'])->toBe([]);
});

it('termín mimo pokrytí map: na jeho straně zůstane okno podle kalendáře, druhá strana se zkrátí', function () {
    // Ranní termín je ve Vídni, kam trasy neumíme.
    [$scene, $prague, , $pilsen] = travelDay(new GeoPoint(48.2082, 16.3738));
    $routing = app(FakeRouting::class);
    $routing->answer($prague, $pilsen, DrivingRoute::found(3600, 93000));
    $routing->answer($pilsen, $prague, DrivingRoute::found(3600, 93000));

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe([['08:00', '09:00'], ['10:00', '12:00'], ['15:00', '16:00']])
        ->and($result['travel'])->toBe(FreeSlotsTool::TRAVEL['incomplete']);
});

it('termín u zakázky bez ověřené adresy: jeho cestu kód nehádá', function () {
    [$scene, $prague, , $pilsen] = travelDay(null);
    $routing = app(FakeRouting::class);
    $routing->answer($prague, $pilsen, DrivingRoute::found(3600, 93000));
    $routing->answer($pilsen, $prague, DrivingRoute::found(3600, 93000));

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe([['08:00', '09:00'], ['10:00', '12:00'], ['15:00', '16:00']])
        ->and($result['travel'])->toBe(FreeSlotsTool::TRAVEL['incomplete']);
});

it('výpadek tras nebo geocodingu: okna zůstanou podle kalendáře a Bára ví, že cestu nezná', function (Closure $outage) {
    [$scene] = travelDay(new GeoPoint(49.1951, 16.6068));
    $outage();

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe(TRAVEL_CALENDAR_WINDOWS)
        ->and($result['travel'])->toBe(FreeSlotsTool::TRAVEL['incomplete']);
})->with([
    'trasy neodpovídají' => [fn () => fn () => app(FakeRouting::class)->unavailable()],
    'geocoding neodpovídá' => [fn () => fn () => app(FakeGeocoding::class)->unavailable()],
    'trasy nemají spojení' => [fn () => fn () => null],
]);

it('zákazník bez ověřené adresy: okna podle kalendáře a trasy se neptají', function () {
    [$scene] = travelDay(new GeoPoint(49.1951, 16.6068), customerHasSite: false);

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe(TRAVEL_CALENDAR_WINDOWS)
        ->and($result['travel'])->toBe(FreeSlotsTool::TRAVEL['no_destination'])
        ->and(app(FakeRouting::class)->matrixQueries())->toBe([]);
});
