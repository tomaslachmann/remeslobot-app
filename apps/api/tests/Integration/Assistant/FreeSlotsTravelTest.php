<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Travel\TravelCoverage;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\FreeSlots\TravelDestination;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\JobStatus;
use App\Domain\Location\GeoPoint;
use App\Domain\Rooms\Room;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\DrivingRoute;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;

/*
 * `list_free_slots` s dojezdy (#143): okna jsou zkrácená o dojezd od termínu před oknem a k termínu
 * po něm a nesou minuty jízdy; co zjistit nejde, kód nehádá a řekne to. „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba
 * 8–16, zaměření hodina. Zákazník bydlí v Praze; řemeslník má ve středu 11. 11. zaměření 9–10
 * u prvního jiného zákazníka a 13–14 u druhého. Podle kalendáře jsou okna 8–9, 10–13 a 14–16.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    // Test počítá dotazy nástroje na mapy a trasy; scénář tahu má vlastní.
    ScriptClock::withoutSlots();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/** Okna středy jen podle kalendáře, bez minut dojezdu. */
const TRAVEL_CALENDAR_WINDOWS = [['08:00', '09:00', '-', '-'], ['10:00', '13:00', '-', '-'], ['14:00', '16:00', '-', '-']];

/** Tatáž okna, když u sousedních termínů dojezd zjistit nešel. */
const TRAVEL_UNKNOWN_WINDOWS = [['08:00', '09:00', '-', null], ['10:00', '13:00', null, null], ['14:00', '16:00', null, '-']];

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

/** Dojezdy mezi Prahou a Plzní, hodina každým směrem. */
function travelPilsenAnHour(GeoPoint $prague, GeoPoint $pilsen): void
{
    app(FakeRouting::class)->answer($prague, $pilsen, DrivingRoute::found(3600, 93000));
    app(FakeRouting::class)->answer($pilsen, $prague, DrivingRoute::found(3600, 93000));
}

/** Tah zákazníka scény, ve kterém se model podívá na středu 11. 11.; vrátí výstup volání. */
function travelCall(Appointments $scene, array $input = []): ToolOutcome
{
    RecordingDecision::forget();
    FakeModel::swap([Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11', ...$input], id: 'call_travel'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($scene->company, (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id')));

    return RecordingDecision::output('call_travel');
}

/**
 * Věta o dojezdu a okna středy: místní hodiny od–do a minuty dojezdu od předchozího a k dalšímu
 * termínu (`'-'` = okno to pole nemá, `null` = dojezd se zjistit nepodařilo).
 *
 * @return array{travel: string, windows: list<array{string, string, int|string|null, int|string|null}>}
 */
function travelWednesday(Appointments $scene, array $input = []): array
{
    $outcome = travelCall($scene, $input);
    expect($outcome->isError)->toBeFalse();
    $body = json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR)['body'];
    $minutes = fn (array $window, string $field) => array_key_exists($field, $window) ? $window[$field] : '-';

    return [
        'travel' => $body['travel'],
        'windows' => array_map(fn (array $window) => [
            substr($window['starts_at'], 11, 5),
            substr($window['ends_at'], 11, 5),
            $minutes($window, 'drive_from_previous_minutes'),
            $minutes($window, 'drive_to_next_minutes'),
        ], $body['windows']),
    ];
}

it('dvě zakázky v jiných městech: okno začne, až řemeslník dojede, skončí, aby stihl další, a nese minuty jízdy', function () {
    [$scene, $prague, $brno, $pilsen] = travelDay(new GeoPoint(49.1951, 16.6068));
    $routing = app(FakeRouting::class);
    // 50 minut a sekunda se zaokrouhlí nahoru na 51 minut.
    $routing->answer($brno, $prague, DrivingRoute::found(3001, 205000));
    $routing->answer($prague, $brno, DrivingRoute::found(7200, 205000));
    travelPilsenAnHour($prague, $pilsen);

    $result = travelWednesday($scene);

    // 8–9 vypadne (do Brna na devátou by musel vyjet v sedm), 10–13 se zúží z obou stran, 14–16 zepředu.
    expect($result['windows'])->toBe([['10:51', '12:00', 51, 60], ['15:00', '16:00', 60, '-']])
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::Counted, null))
        // Jeden dotaz na matici, jen potřebné směry: cíl a dvě místa na každé straně. Každé místo se hledá jednou.
        ->and($routing->matrixQueries())->toEqual([[[$prague, $brno, $pilsen], [$prague, $brno, $pilsen]]])
        ->and($routing->queries())->toBe([])
        ->and(app(FakeGeocoding::class)->placeQueries())->toBe(['place-prague', 'place-morning', 'place-pilsen']);
});

it('okno, do kterého se po dojezdu zaměření nevejde, vypadne', function () {
    [$scene, $prague, $brno, $pilsen] = travelDay(new GeoPoint(49.1951, 16.6068));
    $routing = app(FakeRouting::class);
    $routing->answer($brno, $prague, DrivingRoute::found(7200, 205000));
    $routing->answer($prague, $brno, DrivingRoute::found(60, 1000));
    $routing->answer($prague, $pilsen, DrivingRoute::found(60, 1000));
    $routing->answer($pilsen, $prague, DrivingRoute::found(3660, 93000));

    // Z 8–9 zbude 8:00–8:59, z 10–13 po dvou hodinách jízdy 12:00–12:59, ze 14–16 po 61 minutách 15:01–16:00.
    expect(travelWednesday($scene)['windows'])->toBe([]);
});

it('termín, jehož dojezd zjistit nejde: na jeho straně zůstane okno podle kalendáře, druhá strana se zkrátí', function (?GeoPoint $morning) {
    [$scene, $prague, , $pilsen] = travelDay($morning);
    travelPilsenAnHour($prague, $pilsen);

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe([['08:00', '09:00', '-', null], ['10:00', '12:00', null, 60], ['15:00', '16:00', 60, '-']])
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::Incomplete, null));
})->with([
    'ranní termín je ve Vídni, mimo pokrytí map' => [new GeoPoint(48.2082, 16.3738)],
    'zakázka ranního termínu nemá ověřenou adresu' => [null],
]);

it('výpadek tras: okna zůstanou podle kalendáře a Bára ví, že dojezd nezná', function (bool $down) {
    [$scene] = travelDay(new GeoPoint(49.1951, 16.6068));
    app(FakeRouting::class)->unavailable($down);

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe(TRAVEL_UNKNOWN_WINDOWS)
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::Incomplete, null));
})->with(['trasy neodpovídají' => [true], 'trasy nemají spojení' => [false]]);

it('výpadek geocodingu: skončí u prvního místa, trasy se neptají a okna zůstanou podle kalendáře', function () {
    [$scene] = travelDay(new GeoPoint(49.1951, 16.6068));
    app(FakeGeocoding::class)->unavailable();

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe(TRAVEL_UNKNOWN_WINDOWS)
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::Incomplete, null))
        ->and(app(FakeGeocoding::class)->placeQueries())->toBe(['place-prague'])
        ->and(app(FakeRouting::class)->matrixQueries())->toBe([]);
});

it('po vyčerpání času na polohy se další místa neptají', function () {
    [$scene] = travelDay(new GeoPoint(49.1951, 16.6068));
    config(['routing.travel_lookup_budget' => 0]);

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe(TRAVEL_UNKNOWN_WINDOWS)
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::Incomplete, null))
        ->and(app(FakeGeocoding::class)->placeQueries())->toBe(['place-prague']);
});

/** Zakázka zákazníka dostane adresu, kterou mapa nabídla, ale nikdo ji nepotvrdil. */
function travelUnverifiedAddress(Appointments $scene): void
{
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($scene->jobId, 'Dlouhá 12, Praha', offeredPlaceIds: ['place-prague'])));
}

/** Zákazník nemá žádnou otevřenou zakázku: jediná je dokončená. */
function travelNoOpenJob(Appointments $scene): void
{
    Appointments::ok(Jobs::run($scene->company, new OverrideJobStatus($scene->jobId, JobStatus::Completed, 1)));
}

/** Zákazník má dvě otevřené zakázky, první s ověřenou adresou. */
function travelTwoJobs(Appointments $scene): void
{
    travelSite($scene, 'place-prague', new GeoPoint(50.0875, 14.4213));
    Jobs::create($scene->company, $scene->customerId, 'Kuchyň');
}

it('bez cíle jsou okna podle kalendáře, trasy se neptají a Bára dostane pravý důvod', function (?string $arrange, string $reason) {
    [$scene] = travelDay(new GeoPoint(49.1951, 16.6068), customerHasSite: false);
    if ($arrange !== null) {
        $arrange($scene);
    }

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe(TRAVEL_CALENDAR_WINDOWS)
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::NoDestination, $reason))
        ->and(app(FakeRouting::class)->matrixQueries())->toBe([]);
})->with([
    'zákazník nemá otevřenou zakázku' => ['travelNoOpenJob', TravelDestination::NO_JOB],
    'zakázka nemá adresu' => [null, TravelDestination::NO_ADDRESS],
    'adresa není ověřená na mapě' => ['travelUnverifiedAddress', TravelDestination::UNVERIFIED_ADDRESS],
    'víc otevřených zakázek a žádné job_id' => ['travelTwoJobs', TravelDestination::MANY_JOBS],
]);

it('s víc otevřenými zakázkami se dojezd počítá k té, kterou model pošle v job_id', function () {
    [$scene, $prague, , $pilsen] = travelDay(null);
    Jobs::create($scene->company, $scene->customerId, 'Kuchyň');
    travelPilsenAnHour($prague, $pilsen);

    $result = travelWednesday($scene, ['job_id' => $scene->jobId]);

    expect($result['windows'])->toBe([['08:00', '09:00', '-', null], ['10:00', '12:00', null, 60], ['15:00', '16:00', 60, '-']]);
});

it('job_id, které není otevřenou zakázkou zákazníka, je chyba pro model a kalendář se nečte', function () {
    [$scene] = travelDay(null);

    $invented = (string) Str::uuid7();
    BlindFake::knows($invented, 'vymyšlená zakázka je záměr testu');

    $outcome = travelCall($scene, ['job_id' => $invented]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(TravelDestination::NOT_OPEN_JOB);
});

it('bez sousedních termínů okna dojezd nezkracuje a věta to říká; chybí-li adresa, řekne i to', function (bool $hasSite, ?string $reason) {
    $scene = Appointments::scene();
    if ($hasSite) {
        travelSite($scene, 'place-prague', new GeoPoint(50.0875, 14.4213));
    }

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe([['08:00', '16:00', '-', '-']])
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::NoNeighbours, $reason))
        ->and($result['travel'])->toContain('nemá řemeslník před žádným oknem ani po něm jiný termín')
        ->and(str_contains($result['travel'], 'nemá adresu'))->toBe(! $hasSite)
        ->and(app(FakeGeocoding::class)->placeQueries())->toBe([])
        ->and(app(FakeRouting::class)->matrixQueries())->toBe([]);
})->with([
    'zakázka má ověřenou adresu' => [true, null],
    'zakázka nemá adresu' => [false, TravelDestination::NO_ADDRESS],
]);

it('plně obsazený den nemá okno a věta netvrdí, že řemeslník nemá jiný termín', function () {
    $scene = Appointments::scene();
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 08:00+01,2026-11-11 16:00+01)']);

    $result = travelWednesday($scene);

    expect($result['windows'])->toBe([])
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::NoWindows, TravelDestination::NO_ADDRESS))
        ->and($result['travel'])->toContain('žádné volné okno')
        ->and($result['travel'])->not->toContain('jiný termín');
});
