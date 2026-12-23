<?php

use App\Domain\Actions\Actions;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Booking\FreeWindow;
use App\Domain\Appointments\Travel\DayNeighbours;
use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Script\ScriptSlot;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\Membership;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingResult;
use App\Domain\Geocoding\PlaceLocation;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Location\GeoPoint;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\DrivingRoute;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Konkrétní časy s cestou řemeslníka (#143): podržení, jiné časy z podržení, volné časy scénáře a okno `free_window`,
 * které Bára už nabídla. „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba 8–16 včetně cesty, zaměření hodina.
 * Zákazník bydlí v Praze; z dílny k němu je to 20 minut a sekunda (počítá se 21) a zpět půl hodiny, do Plzně hodina.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    GrantedAreas::install(false);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

const REACHABLE_PRAGUE = [50.0875, 14.4213];
const REACHABLE_PILSEN = [49.7384, 13.3736];

/** Zakázka scény (nebo `$jobId`) dostane ověřené místo `$placeId` s polohou `$at`. */
function reachableSite(Appointments $scene, string $placeId, array $at, ?string $jobId = null): void
{
    $jobId ??= $scene->jobId;
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($jobId, "Adresa {$placeId}", offeredPlaceIds: [$placeId])));
    Appointments::ok(Jobs::run($scene->company, new SetJobSite($jobId, null, $placeId)));
    app(FakeGeocoding::class)->add(new GeocodedPlace($placeId, "Adresa {$placeId}", null, null, null, null, 'CZ', new GeoPoint(...$at)));
}

/** Řemeslník scény má dílnu; z ní je to do Prahy `$there` sekund a zpět půl hodiny. */
function reachableWorkshop(Appointments $scene, int $there = 1201, int $version = 1, float $latitude = 49.95): void
{
    $workshop = new GeoPoint($latitude, 14.07);
    $prague = new GeoPoint(...REACHABLE_PRAGUE);
    Appointments::ok(app(Actions::class)->run($scene->tradesman(), new SetHomeBase(new HomeBase('Dílna, Beroun', point: $workshop), $version)));
    app(FakeRouting::class)->answer($workshop, $prague, DrivingRoute::found($there, 30000));
    app(FakeRouting::class)->answer($prague, $workshop, DrivingRoute::found(1800, 30000));
}

/** Zákazník v Praze a řemeslník s dílnou. */
function reachableScene(int $there = 1201): Appointments
{
    $scene = Appointments::scene();
    reachableSite($scene, 'place-prague', REACHABLE_PRAGUE);
    reachableWorkshop($scene, $there);

    return $scene;
}

/** Jiný zákazník má zaměření v Plzni, hodinu od Prahy. */
function reachablePilsen(Appointments $scene, string $at): void
{
    $other = $scene->otherCustomer('602333444');
    reachableSite($other, 'place-pilsen', REACHABLE_PILSEN);
    $other->agreed(Appointments::slot($at));
    [$prague, $pilsen] = [new GeoPoint(...REACHABLE_PRAGUE), new GeoPoint(...REACHABLE_PILSEN)];
    app(FakeRouting::class)->answer($prague, $pilsen, DrivingRoute::found(3600, 93000));
    app(FakeRouting::class)->answer($pilsen, $prague, DrivingRoute::found(3600, 93000));
}

/** @return array<string, mixed> výsledek `list_free_slots` na středu 11. 11. */
function reachableWednesday(Appointments $scene, ?string $jobId = null): array
{
    RecordingDecision::forget();
    FakeModel::swap([Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11', ...($jobId === null ? [] : ['job_id' => $jobId])], id: 'call_free'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($scene->company, HoldTurns::room($scene));

    return json_decode(RecordingDecision::output('call_free')->text, true, flags: JSON_THROW_ON_ERROR)['body'];
}

/** Dá kód oporu tomu, že Bára zákazníkovi řekne z okna `$windowId` čas středa 10:00? */
function reachableSupported(Appointments $scene, string $windowId): bool
{
    return reachableClaim($scene, $windowId, fn (FreeWindowClaim $kind, array $claim, ScriptContent $script) => $kind->support($claim, $script)) !== null;
}

/** Zeptá se tvrzení `free_window` na čas středa 10:00 z okna `$windowId`. */
function reachableClaim(Appointments $scene, string $windowId, Closure $ask): mixed
{
    $script = app(Script::class)->forApproval($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'));

    return CompanyContext::run($scene->company->id, fn () => $ask(app(FreeWindowClaim::class), ['kind' => 'free_window', 'window_id' => $windowId, 'starts_at' => ['2026-11-11T10:00:00+01:00']], $script));
}

/** @return list<string> začátky volných časů zaměření pro zakázku scény */
function reachableTimes(Appointments $scene): array
{
    $times = app(ReachableTimes::class)->insteadOf($scene->company->id, $scene->workerId, AppointmentKind::Survey, Appointments::slot('2026-11-11 09:00'), $scene->jobId);

    return array_map(fn (TimeRange $time) => $time->start->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'), $times);
}

it('podržení času, ve kterém by řemeslník nestihl cestu, neprojde a model dostane časy, které stihne', function (string $time) {
    $scene = reachableScene();
    reachablePilsen($scene, '2026-11-11 11:00');

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot($time), $scene->jobId));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toContain(HoldAppointmentTool::NO_TRAVEL)
        // První úterní čas po cestě z dílny (8:21) a první středeční, oba na celou čtvrthodinu.
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-10 08:30', '2026-11-11 08:30'])
        ->and(array_filter(HoldTurns::appointments($scene), fn ($appointment) => $appointment->job_id === $scene->jobId))->toBe([]);
})->with([
    'z dílny by dojel až v 8:21' => ['2026-11-11 08:20'],
    'do Plzně by na 11:00 nestihl dojet' => ['2026-11-11 09:01'],
    'z Plzně dojede až ve 13:00' => ['2026-11-11 12:59'],
    'zpátky v dílně by byl po konci pracovní doby' => ['2026-11-11 14:31'],
]);

it('podržení času, který řemeslník i s cestou právě stihne, projde', function (string $time) {
    $scene = reachableScene();
    reachablePilsen($scene, '2026-11-11 11:00');

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot($time), $scene->jobId));

    expect($result->isError)->toBeFalse()
        ->and(array_column(array_filter(HoldTurns::appointments($scene), fn ($appointment) => $appointment->job_id === $scene->jobId), 'state'))->toBe([AppointmentState::AwaitingTradesman]);
})->with(['2026-11-11 08:21', '2026-11-11 09:00', '2026-11-11 13:00', '2026-11-11 14:30']);

it('cesta, kterou nejde zjistit, podržení nebrání', function (Closure $scene) {
    $scene = $scene();

    expect(HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 08:00'), $scene->jobId))->isError)->toBeFalse();
})->with([
    'zakázka bez adresy' => [function () {
        $scene = Appointments::scene();
        reachableWorkshop($scene);

        return $scene;
    }],
    'trasy neodpovídají' => [function () {
        $scene = reachableScene();
        app(FakeRouting::class)->unavailable();

        return $scene;
    }],
    'geocoding neodpovídá' => [function () {
        $scene = reachableScene();
        app(FakeGeocoding::class)->unavailable();

        return $scene;
    }],
]);

it('obsazený čas odmítne dál kalendář a na cestu se kvůli němu nikdo neptá', function (string $at, array $free) {
    $scene = reachableScene();
    reachablePilsen($scene, $at);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot($at), $scene->jobId));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->not->toContain(HoldAppointmentTool::NO_TRAVEL)
        ->and(HoldTurns::freeSlots($result))->toBe($free);
})->with([
    'cestu by stihl' => ['2026-11-11 11:00', ['2026-11-10 08:30', '2026-11-11 08:30']],
    'nestihl by ani cestu z dílny' => ['2026-11-11 08:00', ['2026-11-10 08:30', '2026-11-11 10:00']],
]);

it('práce o víc částech: cestu musí stihnout každá část', function (string $second, bool $refused) {
    $scene = reachableScene();
    $parts = [Appointments::slot('2026-11-12 09:00', 120), Appointments::slot($second, 120)];

    expect(HoldTurns::turn($scene, HoldTurns::input($parts, $scene->jobId, kind: 'work'))->isError)->toBe($refused);
})->with([
    'druhá část začíná dřív, než dojede' => ['2026-11-13 08:00', true],
    'obě stihne' => ['2026-11-13 08:30', false],
]);

it('po srážce dostane model jiné časy i s cestou', function () {
    $scene = reachableScene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    // Středa 8:21–9:00 je na zaměření krátká.
    expect($result->isError)->toBeFalse()
        ->and($result->text)->toContain('Kryje se s jiným čekajícím termínem')
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-10 08:30', '2026-11-11 10:00']);
});

it('volné časy se hledají v dalších dnech, dokud časů není dost, a bez známé adresy jsou podle kalendáře', function () {
    $scene = reachableScene();
    // V úterý má řemeslník volno jen 8–9, po cestě z dílny se zaměření nevejde.
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-10 09:00+01,2026-11-10 16:00+01)']);
    $unknown = Appointments::scene(phone: '777654321');
    reachableWorkshop($unknown);

    expect(reachableTimes($scene))->toBe(['2026-11-11 08:30', '2026-11-12 08:30'])
        ->and(app(FakeRouting::class)->matrixQueries())->toHaveCount(2)
        ->and(reachableTimes($unknown))->toBe(['2026-11-10 08:00', '2026-11-11 08:00']);
});

it('když cesta spotřebuje celý den, volný čas žádný není', function () {
    expect(reachableTimes(reachableScene(there: 8 * 3600)))->toBe([]);
});

it('okno, které Bára už nabídla, platí, dokud se nezmění, z čeho je cesta spočítaná', function (Closure $change, bool $supported) {
    $scene = reachableScene();
    $window = reachableWednesday($scene)['windows'][0]['id'];
    expect(reachableSupported($scene, $window))->toBeTrue();
    $asked = count(app(FakeRouting::class)->matrixQueries());

    $change($scene);

    expect(reachableSupported($scene, $window))->toBe($supported)
        ->and(app(FakeRouting::class)->matrixQueries())->toHaveCount($asked);
})->with([
    'přibyl termín po okně; 10–11 je dál volno' => [fn (Appointments $scene) => reachablePilsen($scene, '2026-11-11 11:30'), false],
    'přibyl termín před oknem' => [fn (Appointments $scene) => reachablePilsen($scene, '2026-11-11 08:30'), false],
    'přibyl termín jiný den' => [fn (Appointments $scene) => reachablePilsen($scene, '2026-11-12 11:30'), true],
    'řemeslník ten den začíná později' => [fn (Appointments $scene) => $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 08:00+01,2026-11-11 09:00+01)']), false],
    'řemeslník vyjíždí odjinud' => [fn (Appointments $scene) => reachableWorkshop($scene, version: 2, latitude: 49.5), false],
    'zákazník má jinou adresu' => [fn (Appointments $scene) => reachableSite($scene, 'place-pilsen', REACHABLE_PILSEN), false],
    'trasy neodpovídají' => [fn (Appointments $scene) => app(FakeRouting::class)->unavailable(), true],
]);

it('okno vydané podle kalendáře přestane platit, když zákazník řekne adresu', function () {
    $scene = Appointments::scene();
    reachableWorkshop($scene);
    $window = reachableWednesday($scene)['windows'][0]['id'];
    expect(reachableSupported($scene, $window))->toBeTrue();

    reachableSite($scene, 'place-prague', REACHABLE_PRAGUE);

    expect(reachableSupported($scene, $window))->toBeFalse();
});

it('okno hledané, jako by nabídka čekající na zákazníka neblokovala, platí; s cizím termínem ne', function (bool $own, string $at) {
    $scene = reachableScene();
    $holder = $own ? $scene : $scene->otherCustomer();
    $offer = $holder->held($holder->tradesman(), Appointments::slot($at));
    $id = CompanyContext::run($scene->company->id, function () use ($scene, $offer): string {
        $day = new TimeRange(Appointments::at('2026-11-11 08:00'), Appointments::at('2026-11-11 16:00'));
        $leg = app(DayNeighbours::class)->of($scene->workerId, [$day], Timezone::fromName(Appointments::TIMEZONE), [$offer])[0];

        return new FreeWindow($scene->company->id, $scene->workerId, AppointmentKind::Survey, $day, 60, $leg->basis('place-prague', Membership::activeFor($scene->workerId)?->homeBase()))->id;
    });

    expect(reachableSupported($scene, $id))->toBe($own);
})->with([
    'vlastní nabídka' => [true, '2026-11-11 12:00'],
    // Bez ní den začíná v 8:00, s ní až v 9:00.
    'vlastní nabídka na začátku dne' => [true, '2026-11-11 08:00'],
    'nabídka jinému zákazníkovi' => [false, '2026-11-11 12:00'],
]);

it('okno na minuty nese pokyn ke kulatým časům, okno na čtvrthodiny ne', function (int $there, bool $hint) {
    $body = reachableWednesday(reachableScene($there));

    expect($body['times_hint'] ?? null)->toBe($hint ? FreeSlotsTool::EVEN_TIMES : null);
})->with(['8:21' => [1201, true], '8:30' => [1800, false]]);

it('volné časy scénáře počítají s cestou a tah je dostane, i když se zbytek kontextu skládá v transakci', function () {
    $scene = reachableScene();
    ScriptClock::pin(Appointments::at('2026-11-09 10:00'));
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, HoldTurns::room($scene));
    $prompt = implode("\n", array_map(fn ($segment) => $segment->text, $model->prompts()[0]->stablePrefix));

    expect(Turns::all($scene->company)[0]->state)->toBe('done')
        ->and($prompt)->toContain('2026-11-10T08:30:00+01:00')->toContain('2026-11-11T08:30:00+01:00')
        ->not->toContain('2026-11-10T08:00:00+01:00');
});

it('výpadek map nebo tras: tah doběhne a scénář má časy podle kalendáře', function (string $service) {
    $scene = reachableScene();
    ScriptClock::pin(Appointments::at('2026-11-09 10:00'));
    app($service)->unavailable();
    $model = FakeModel::swap([Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, HoldTurns::room($scene));
    $prompt = implode("\n", array_map(fn ($segment) => $segment->text, $model->prompts()[0]->stablePrefix));

    expect(Turns::all($scene->company)[0]->state)->toBe('done')
        ->and($prompt)->toContain('2026-11-10T08:00:00+01:00')->toContain('2026-11-11T08:00:00+01:00');
})->with(['trasy' => [FakeRouting::class], 'geocoding' => [FakeGeocoding::class]]);

it('čas ze scénáře tvrzení ověří podle jeho id, bez dotazu na trasy', function () {
    $scene = reachableScene();
    $now = Appointments::at('2026-11-09 10:00');
    $slots = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', $now)->slots;
    $asked = count(app(FakeRouting::class)->matrixQueries());

    $claims = app(Script::class)->forClaims($scene->company->id, $scene->customerId, 'sms', $now);

    expect($asked)->toBe(1)
        ->and($claims->slots)->toBe([])
        ->and($claims->slot($slots[0]->id)?->during)->toEqual(Appointments::slot('2026-11-10 08:30'))
        ->and(app(FakeRouting::class)->matrixQueries())->toHaveCount(1);
});

it('odpověď s časem ze scénáře odejde a její kontrola se na trasy znovu neptá', function () {
    $scene = reachableScene();
    $now = Appointments::at('2026-11-09 10:00');
    ScriptClock::pin($now);
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $slot = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', $now)->slots[0];
    FakeModel::swap([ReplyTurns::call('Můžu {claim:1}.', [['kind' => 'slot', 'slot_id' => $slot->id]]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room = HoldTurns::room($scene));

    // Jednou se ptala příprava testu, jednou kontext tahu.
    expect(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Můžu v úterý 10. listopadu v 8:30.'])
        ->and(app(FakeRouting::class)->matrixQueries())->toHaveCount(2);
});

it('scénář nepočítá cestu k nabídce, která čeká na zákazníka', function () {
    $scene = reachableScene();
    reachablePilsen($scene, '2026-11-10 12:00');
    // Do Plzně tentokrát tři hodiny: ráno se zaměření nevejde, i když by k vlastní nabídce v 11:00 nejel nikam.
    app(FakeRouting::class)->answer(new GeoPoint(...REACHABLE_PRAGUE), new GeoPoint(...REACHABLE_PILSEN), DrivingRoute::found(10800, 93000));
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-10 11:00'));

    $slots = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots;

    expect($slots[0]->during)->toEqual(Appointments::slot('2026-11-10 14:00'));
});

it('scénář cestu počítá, jen když je jasné, ke které zakázce by se jelo', function () {
    $scene = reachableScene();
    Jobs::create($scene->company, $scene->customerId);

    $slots = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots;

    expect(array_map(fn (ScriptSlot $slot) => $slot->during, $slots))->toEqual([Appointments::slot('2026-11-10 08:00'), Appointments::slot('2026-11-11 08:00')])
        ->and(app(FakeRouting::class)->matrixQueries())->toBe([]);
});

it('rada k neplatnému oknu řekne pravý důvod: jiná cesta není obsazený čas', function (string $at, string $advice) {
    $scene = reachableScene();
    $window = reachableWednesday($scene)['windows'][0]['id'];

    reachablePilsen($scene, $at);

    expect(reachableClaim($scene, $window, fn (FreeWindowClaim $kind, array $claim, ScriptContent $script) => $kind->retryAdvice($claim, $script)))->toBe($advice);
})->with([
    '10–11 je dál volno, změnila se cesta' => ['2026-11-11 11:30', FreeWindowClaim::TRAVEL_CHANGED],
    '10:00 je obsazené' => ['2026-11-11 10:00', FreeWindowClaim::TAKEN],
]);

it('zákazník se dvěma otevřenými zakázkami: platí okno spočítané pro kteroukoli z nich i okno bez cíle', function (bool $withJob) {
    $scene = reachableScene();
    reachableSite($scene, 'place-brno', [49.1951, 16.6068], Jobs::create($scene->company, $scene->customerId));
    $window = reachableWednesday($scene, $withJob ? $scene->jobId : null)['windows'][0];

    expect($window['starts_at'])->toBe($withJob ? '2026-11-11T08:21:00+01:00' : '2026-11-11T08:00:00+01:00')
        ->and(reachableSupported($scene, $window['id']))->toBeTrue();

    reachablePilsen($scene, '2026-11-11 11:30');

    // Okno bez cíle s cestou nepočítalo, takže se ho změna cesty netýká.
    expect(reachableSupported($scene, $window['id']))->toBe(! $withJob);
})->with(['s job_id' => true, 'bez job_id' => false]);

it('nabídka, která čeká na zákazníka, není soused: podržení počítá cestu až k dalšímu termínu dne', function (string $at, bool $refused) {
    $scene = reachableScene();
    reachablePilsen($scene, '2026-11-11 12:00');
    // Do Plzně je to tentokrát hodina a půl, takže z Prahy musí vyjet v 10:30; k vlastní nabídce v 11:00 by nejel nikam.
    app(FakeRouting::class)->answer(new GeoPoint(...REACHABLE_PRAGUE), new GeoPoint(...REACHABLE_PILSEN), DrivingRoute::found(5400, 93000));
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 11:00'));

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot($at), $scene->jobId));

    expect($result->isError)->toBe($refused);
})->with(['konec v 10:31' => ['2026-11-11 09:31', true], 'konec v 10:30' => ['2026-11-11 09:30', false]]);

it('okno vedle nabídky, která čeká na zákazníka, má stejnou cestu v list_free_slots i při ověření', function () {
    $scene = reachableScene();
    reachablePilsen($scene, '2026-11-11 12:00');
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 11:00'));

    $window = reachableWednesday($scene)['windows'][0];

    // Bez vlastní nabídky je dalším termínem Plzeň ve 12:00, hodinu cesty daleko.
    expect($window['ends_at'])->toBe('2026-11-11T11:00:00+01:00')
        ->and($window['drive_to_next_minutes'])->toBe(60)
        ->and(reachableSupported($scene, $window['id']))->toBeTrue();
});

it('jiné časy po srážce nepočítají cestu od podržení, místo kterého se hledají', function () {
    $scene = reachableScene();
    $other = $scene->otherCustomer('602333444');
    reachableSite($other, 'place-pilsen', REACHABLE_PILSEN);
    $other->held($other->customer(), Appointments::slot('2026-11-11 08:30'));
    app(FakeRouting::class)->answer(new GeoPoint(...REACHABLE_PILSEN), new GeoPoint(...REACHABLE_PRAGUE), DrivingRoute::found(3600, 93000));

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    // Kalendář je volný od 10:00, z Plzně dojede v 10:30.
    expect($result->text)->toContain('Kryje se s jiným čekajícím termínem')
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-10 08:30', '2026-11-11 10:30']);
});

it('termín jiného zákazníka na začátku dne neposune odjezd z dílny', function (string $at, bool $refused) {
    $scene = reachableScene();
    $other = $scene->otherCustomer('602333444');
    $other->held($other->customer(), Appointments::slot('2026-11-11 08:00'));

    expect(HoldTurns::turn($scene, HoldTurns::input(Appointments::slot($at), $scene->jobId))->isError)->toBe($refused);
})->with(['z dílny dojede v 8:21' => ['2026-11-11 08:30', false], 'v 8:20 tam ještě není' => ['2026-11-11 08:20', true]]);

it('rozpočet platí pro celý dotaz: po jeho vyčerpání se na polohy ani na trasy dalších dnů nikdo neptá', function () {
    $scene = reachableScene();
    // Úterý je na zaměření krátké, takže se po středě hledá i ve čtvrtek.
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-10 09:00+01,2026-11-10 16:00+01)']);
    reachablePilsen($scene, '2026-11-11 12:00');
    $thursday = $scene->otherCustomer('602555666');
    reachableSite($thursday, 'place-brno', [49.1951, 16.6068]);
    $thursday->agreed(Appointments::slot('2026-11-12 12:00'));
    config(['routing.travel_lookup_budget' => 0.3]);
    app()->instance(Geocoding::class, new readonly class(app(FakeGeocoding::class)) implements Geocoding
    {
        public function __construct(private FakeGeocoding $fake) {}

        public function search(string $address): GeocodingResult
        {
            return $this->fake->search($address);
        }

        public function place(string $placeId): GeocodingResult
        {
            return $this->fake->place($placeId);
        }

        public function location(string $placeId): PlaceLocation
        {
            usleep(200_000);

            return $this->fake->location($placeId);
        }
    });
    $before = count(app(FakeGeocoding::class)->placeQueries());

    $times = reachableTimes($scene);

    // Ve čtvrtek už jen podle kalendáře, od 8:00.
    expect($times)->toBe(['2026-11-11 08:30', '2026-11-12 08:00'])
        ->and(array_slice(app(FakeGeocoding::class)->placeQueries(), $before))->toBe(['place-prague', 'place-pilsen'])
        ->and(app(FakeRouting::class)->matrixQueries())->toHaveCount(1);
});
