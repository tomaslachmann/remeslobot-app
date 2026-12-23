<?php

use App\Domain\Actions\Actions;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Travel\HomeTravel;
use App\Domain\Appointments\Travel\TravelCoverage;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\FreeSlots\HomeTravelFact;
use App\Domain\Assistant\Tools\FreeSlots\TravelDestination;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\HomeBase\MemberHomeBases;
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
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;

/*
 * `list_free_slots` s cestou z výchozího místa řemeslníka (#143): okno, před kterým ten den nemá termín, začne
 * nejdřív po cestě z výchozího místa k zákazníkovi, a okno, po kterém ho nemá, skončí tak, aby se stihl vrátit.
 * Co zjistit nejde, kód nehádá a řekne to faktem `home_travel`. „Teď“ je pondělí 9. 11. 2026 10:00, pracovní
 * doba 8–16, zaměření hodina, dotaz na středu 11. 11. Trasy počítá jen falešný ovladač.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    // Test počítá dotazy nástroje na mapy a trasy; scénář tahu má vlastní.
    ScriptClock::withoutSlots();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

const HOME_PRAGUE = [50.0875, 14.4213];
const HOME_PILSEN = [49.7384, 13.3736];
const HOME_WORKSHOP = [49.9500, 14.0700];

/** Zakázka scény dostane ověřené místo `$placeId` s polohou `$at`. */
function homeSite(Appointments $scene, string $placeId, array $at): GeoPoint
{
    $point = new GeoPoint(...$at);
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($scene->jobId, "Adresa {$placeId}", offeredPlaceIds: [$placeId])));
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($scene->jobId, null, $placeId)));
    app(FakeGeocoding::class)->add(new GeocodedPlace($placeId, "Adresa {$placeId}", null, null, null, null, 'CZ', $point));

    return $point;
}

/** Řemeslník scény má dílnu s vlastní polohou; z ní je to k zákazníkovi `$there` sekund a zpět `$back`. */
function homeWorkshop(Appointments $scene, ?GeoPoint $customer = null, int $there = 1201, int $back = 1800): GeoPoint
{
    $workshop = new GeoPoint(...HOME_WORKSHOP);
    Appointments::ok(app(Actions::class)->run($scene->tradesman(), new SetHomeBase(new HomeBase('Dílna, Polní 3, Beroun', point: $workshop), 1)));
    if ($customer !== null) {
        app(FakeRouting::class)->answer($workshop, $customer, DrivingRoute::found($there, 30000));
        app(FakeRouting::class)->answer($customer, $workshop, DrivingRoute::found($back, 30000));
    }

    return $workshop;
}

/** Jiný zákazník má ve středu zaměření 11–12 v Plzni, hodinu jízdy od Prahy každým směrem. */
function homePilsenAtEleven(Appointments $scene, GeoPoint $prague): GeoPoint
{
    $other = $scene->otherCustomer('602333444');
    $pilsen = homeSite($other, 'place-pilsen', HOME_PILSEN);
    $other->agreed(Appointments::slot('2026-11-11 11:00'));
    app(FakeRouting::class)->answer($prague, $pilsen, DrivingRoute::found(3600, 93000));
    app(FakeRouting::class)->answer($pilsen, $prague, DrivingRoute::found(3600, 93000));

    return $pilsen;
}

/**
 * Tah zákazníka scény, ve kterém se model podívá na středu 11. 11. (nebo až do dne `$to`): věty o dojezdu a okna jako místní hodiny
 * od–do s minutami dojezdu, které okno nese (bez předpony `drive_` a přípony `_minutes`).
 *
 * @return array{travel: string, home_travel: string, windows: list<array{string, string, array<string, int|null>}>}
 */
function homeWednesday(Appointments $scene, string $to = '2026-11-11'): array
{
    RecordingDecision::forget();
    FakeModel::swap([Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => $to], id: 'call_home'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($scene->company, (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id')));
    $outcome = RecordingDecision::output('call_home');
    expect($outcome->isError)->toBeFalse();
    $body = json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR)['body'];

    return [
        'travel' => $body['travel'],
        'home_travel' => $body['home_travel'],
        'windows' => array_map(function (array $window) {
            $drive = [];
            foreach ($window as $field => $value) {
                if (str_starts_with($field, 'drive_')) {
                    $drive[substr($field, 6, -8)] = $value;
                }
            }

            return [substr($window['starts_at'], 11, 5), substr($window['ends_at'], 11, 5), $drive];
        }, $body['windows']),
    ];
}

it('první okno dne začne po cestě z výchozího místa a poslední skončí, aby se řemeslník stihl vrátit; vše jedním dotazem', function () {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    $pilsen = homePilsenAtEleven($scene, $prague);
    // 20 minut a sekunda tam se zaokrouhlí nahoru na 21 minut, zpět půl hodiny.
    $workshop = homeWorkshop($scene, $prague);

    $result = homeWednesday($scene);

    // Podle kalendáře 8–11 a 12–16.
    expect($result['windows'])->toBe([
        ['08:21', '10:00', ['from_home' => 21, 'to_next' => 60]],
        ['13:00', '15:30', ['from_previous' => 60, 'to_home' => 30]],
    ])
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::Counted, null))
        ->and($result['home_travel'])->toBe(HomeTravelFact::of(HomeTravel::Counted))
        // Cesta z výchozího místa je v téže matici jako cesta mezi sousedními termíny: cíl, termín, výchozí místo.
        ->and(app(FakeRouting::class)->matrixQueries())->toEqual([[[$prague, $pilsen, $workshop], [$prague, $pilsen, $workshop]]])
        ->and(app(FakeRouting::class)->queries())->toBe([])
        // Vlastní souřadnice dílny se na mapě nehledají.
        ->and(app(FakeGeocoding::class)->placeQueries())->toBe(['place-prague', 'place-pilsen']);
});

it('den bez termínů: okno se zkrátí o cestu z výchozího místa k zákazníkovi a zpět', function () {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    $workshop = homeWorkshop($scene, $prague);

    $result = homeWednesday($scene);

    expect($result['windows'])->toBe([['08:21', '15:30', ['from_home' => 21, 'to_home' => 30]]])
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::NoNeighbours, null))
        ->and($result['home_travel'])->toBe(HomeTravelFact::of(HomeTravel::Counted))
        ->and(app(FakeRouting::class)->matrixQueries())->toEqual([[[$prague, $workshop], [$prague, $workshop]]]);
});

it('volno po jiném obsazení než termínu: z výchozího místa se vyjíždí už na začátku prvního volna dne', function () {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    homeWorkshop($scene, $prague, there: 5400, back: 5400);
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 09:00+01,2026-11-11 10:00+01)']);

    // 8–9 po hodině a půl cesty nezbude; v 10:00 už řemeslník u zákazníka být může (vyjel v 8:00), zpět musí vyjet ve 14:30.
    expect(homeWednesday($scene)['windows'])->toBe([['10:00', '14:30', ['from_home' => 90, 'to_home' => 90]]]);
});

it('výchozí místo ověřené na mapě se hledá hned po cíli a jeho poloha jde do stejné matice', function () {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    $home = new GeoPoint(...HOME_WORKSHOP);
    app(FakeGeocoding::class)->add(new GeocodedPlace('place-home', 'Polní 3, Beroun', null, null, null, null, 'CZ', $home));
    Appointments::ok(app(MemberHomeBases::class)->confirm($scene->tradesman(), 'Polní 3, Beroun', 'place-home', 1));
    app(FakeRouting::class)->answer($home, $prague, DrivingRoute::found(1800, 30000));
    app(FakeRouting::class)->answer($prague, $home, DrivingRoute::found(1800, 30000));

    $result = homeWednesday($scene);

    expect($result['windows'])->toBe([['08:30', '15:30', ['from_home' => 30, 'to_home' => 30]]])
        ->and(app(FakeRouting::class)->matrixQueries())->toEqual([[[$prague, $home], [$prague, $home]]]);
});

it('neznámé výchozí místo okno nezkrátí a výsledek to řekne jako fakt; cesta mezi termíny se počítá dál', function (?HomeBase $homeBase, HomeTravel $fact) {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    $pilsen = homePilsenAtEleven($scene, $prague);
    if ($homeBase !== null) {
        Appointments::ok(app(Actions::class)->run($scene->tradesman(), new SetHomeBase($homeBase, 1)));
    }

    $result = homeWednesday($scene);

    expect($result['windows'])->toBe([['08:00', '10:00', ['to_next' => 60]], ['13:00', '16:00', ['from_previous' => 60]]])
        ->and($result['home_travel'])->toBe(HomeTravelFact::of($fact))
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::Counted, null))
        ->and(app(FakeRouting::class)->matrixQueries())->toEqual([[[$prague, $pilsen], [$prague, $pilsen]]]);
})->with([
    'řemeslník výchozí místo ještě neřekl' => [null, HomeTravel::NoHomeBase],
    'výchozí místo je jen adresa bez polohy' => [new HomeBase('Polní 3, Beroun'), HomeTravel::NoPosition],
]);

it('cesta z výchozího místa, kterou trasy neznají: okno zůstane na té straně podle kalendáře a minuty jsou null', function () {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    homePilsenAtEleven($scene, $prague);
    $workshop = homeWorkshop($scene);
    app(FakeRouting::class)->answer($prague, $workshop, DrivingRoute::found(1800, 30000));

    $result = homeWednesday($scene);

    expect($result['windows'])->toBe([
        ['08:00', '10:00', ['from_home' => null, 'to_next' => 60]],
        ['13:00', '15:30', ['from_previous' => 60, 'to_home' => 30]],
    ])
        ->and($result['home_travel'])->toBe(HomeTravelFact::of(HomeTravel::Incomplete))
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::Counted, null));
});

it('neznámá adresa zákazníka: okna jsou podle kalendáře, trasy se neptají a oba fakty říkají proč', function () {
    $scene = Appointments::scene();
    homeWorkshop($scene);
    $other = $scene->otherCustomer('602333444');
    homeSite($other, 'place-pilsen', HOME_PILSEN);
    $other->agreed(Appointments::slot('2026-11-11 11:00'));

    $result = homeWednesday($scene);

    expect($result['windows'])->toBe([['08:00', '11:00', []], ['12:00', '16:00', []]])
        ->and($result['home_travel'])->toBe(HomeTravelFact::of(HomeTravel::NoDestination))
        ->and($result['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::NoDestination, TravelDestination::NO_ADDRESS))
        ->and(app(FakeGeocoding::class)->placeQueries())->toBe([])
        ->and(app(FakeRouting::class)->matrixQueries())->toBe([]);
});

it('den plný termínů od rána do večera cestu z výchozího místa nepočítá', function () {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    $pilsen = homePilsenAtEleven($scene, $prague);
    $other = $scene->otherCustomer('602555666');
    $other->agreed(Appointments::slot('2026-11-11 08:00'));
    $other->agreed(Appointments::slot('2026-11-11 15:00'));
    homeWorkshop($scene, $prague);

    $result = homeWednesday($scene);

    // Okna 9–11 a 12–15 leží mezi termíny; ranní a večerní termín nemají ověřené místo.
    expect($result['windows'])->toBe([['09:00', '10:00', ['from_previous' => null, 'to_next' => 60]], ['13:00', '15:00', ['from_previous' => 60, 'to_next' => null]]])
        ->and($result['home_travel'])->toBe(HomeTravelFact::of(HomeTravel::NoSides))
        ->and(app(FakeRouting::class)->matrixQueries())->toEqual([[[$prague, $pilsen], [$prague, $pilsen]]]);
});

it('izolace firem: výchozí místo ani termíny cizí firmy okna nezkracují', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(phone: '777654321');
    $pragueA = homeSite($a, 'place-prague-a', HOME_PRAGUE);
    $pragueB = homeSite($b, 'place-prague-b', [50.1000, 14.4500]);
    // Firma B má dílnu i termín v Plzni; firma A o řemeslníkovi neví, odkud vyjíždí.
    $workshop = homeWorkshop($b, $pragueB);
    app(FakeRouting::class)->answer($workshop, $pragueA, DrivingRoute::found(1201, 30000));
    app(FakeRouting::class)->answer($pragueA, $workshop, DrivingRoute::found(1800, 30000));
    $pilsen = homePilsenAtEleven($b, $pragueB);

    $forA = homeWednesday($a);
    $queriesA = app(FakeRouting::class)->matrixQueries();
    $forB = homeWednesday($b);

    expect($forA['windows'])->toBe([['08:00', '16:00', []]])
        ->and($forA['home_travel'])->toBe(HomeTravelFact::of(HomeTravel::NoHomeBase))
        ->and($forA['travel'])->toBe(FreeSlotsTool::travel(TravelCoverage::NoNeighbours, null))
        ->and($queriesA)->toBe([])
        ->and($forB['windows'])->toBe([
            ['08:21', '10:00', ['from_home' => 21, 'to_next' => 60]],
            ['13:00', '15:30', ['from_previous' => 60, 'to_home' => 30]],
        ])
        ->and(app(FakeRouting::class)->matrixQueries())->toEqual([[[$pragueB, $pilsen, $workshop], [$pragueB, $pilsen, $workshop]]]);
});

it('každý den období má vlastní první a poslední okno', function () {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    homePilsenAtEleven($scene, $prague);
    homeWorkshop($scene, $prague);

    // Středa má v 11–12 termín v Plzni, čtvrtek je bez termínů; matice je i tak jedna.
    expect(homeWednesday($scene, to: '2026-11-12')['windows'])->toBe([
        ['08:21', '10:00', ['from_home' => 21, 'to_next' => 60]],
        ['13:00', '15:30', ['from_previous' => 60, 'to_home' => 30]],
        ['08:21', '15:30', ['from_home' => 21, 'to_home' => 30]],
    ])->and(app(FakeRouting::class)->matrixQueries())->toHaveCount(1);
});

it('vícedenní termín: druhý den se jede od jeho části toho dne, z výchozího místa ne', function () {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    homeWorkshop($scene, $prague);
    $other = $scene->otherCustomer('602333444');
    $pilsen = homeSite($other, 'place-pilsen', HOME_PILSEN);
    app(FakeRouting::class)->answer($pilsen, $prague, DrivingRoute::found(3600, 93000));
    app(FakeRouting::class)->answer($prague, $pilsen, DrivingRoute::found(3600, 93000));
    Appointments::ok($other->hold($other->tradesman(), [Appointments::slot('2026-11-11 08:00', 480), Appointments::slot('2026-11-12 08:00', 120)], AppointmentKind::Work));

    // Středa je celá obsazená; ve čtvrtek práce končí v 10:00 v Plzni.
    expect(homeWednesday($scene, to: '2026-11-12')['windows'])->toBe([['11:00', '15:30', ['from_previous' => 60, 'to_home' => 30]]]);
});

it('okno kratší než cesta vypadne a výsledek řekne, že volno kvůli cestě chybí', function (int $there, array $windows) {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    homeWorkshop($scene, $prague, there: $there, back: 4 * 3600);

    $result = homeWednesday($scene);

    expect($result['windows'])->toBe($windows)
        ->and($result['home_travel'])->toContain('Volno, do kterého se po započtení cesty čas nevejde, mezi okny není.')
        ->and($result['home_travel'])->toContain('zákazník neví');
})->with([
    // Z 8–16 zbude po čtyřech hodinách zpět 8–12.
    'zaměření se vejde přesně' => [3 * 3600, [['11:00', '12:00', ['from_home' => 180, 'to_home' => 240]]]],
    'o minutu se nevejde' => [3 * 3600 + 60, []],
    'cesta tam a zpět je delší než celý den' => [5 * 3600, []],
]);

it('poloha výchozího místa, kterou mapa teď nevrátí: okno zůstane na té straně podle kalendáře, sousední termíny se počítají', function (bool $exhausted, array $asked, ?int $toNext, string $end) {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    homePilsenAtEleven($scene, $prague);
    // Uložený odkaz na místo, které mapa nezná.
    Appointments::ok(app(Actions::class)->run($scene->tradesman(), new SetHomeBase(new HomeBase('Polní 3, Beroun', 'place-home'), 1)));
    if ($exhausted) {
        config(['routing.travel_lookup_budget' => 0]);
    }

    $result = homeWednesday($scene);

    expect($result['windows'][0])->toBe(['08:00', $end, ['from_home' => null, 'to_next' => $toNext]])
        ->and($result['home_travel'])->toBe(HomeTravelFact::of(HomeTravel::Incomplete))
        ->and(app(FakeGeocoding::class)->placeQueries())->toBe($asked);
})->with([
    'mapa místo nezná' => [false, ['place-prague', 'place-home', 'place-pilsen'], 60, '10:00'],
    'na výchozí místo už nezbyl čas' => [true, ['place-prague'], null, '11:00'],
]);

it('vlastní souřadnice výchozího místa platí, i když na hledání dalších míst nezbyl čas', function () {
    $scene = Appointments::scene();
    homeWorkshop($scene, homeSite($scene, 'place-prague', HOME_PRAGUE));
    config(['routing.travel_lookup_budget' => 0]);

    expect(homeWednesday($scene)['windows'])->toBe([['08:21', '15:30', ['from_home' => 21, 'to_home' => 30]]]);
});

it('výpadek služby při známém výchozím místě: okno zůstane podle kalendáře, minuty jsou null a výsledek to řekne', function (string $service) {
    $scene = Appointments::scene();
    $prague = homeSite($scene, 'place-prague', HOME_PRAGUE);
    homeWorkshop($scene, $prague);
    app($service)->unavailable();

    $result = homeWednesday($scene);

    expect($result['windows'])->toBe([['08:00', '16:00', ['from_home' => null, 'to_home' => null]]])
        ->and($result['home_travel'])->toBe(HomeTravelFact::of(HomeTravel::Incomplete));
})->with([
    'trasy neodpovídají' => [FakeRouting::class],
    'geocoding neodpovídá' => [FakeGeocoding::class],
]);
