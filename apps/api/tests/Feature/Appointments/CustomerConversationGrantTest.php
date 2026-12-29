<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\ReleaseLostHold;
use App\Domain\Appointments\Actions\ReleaseOrphanedReschedule;
use App\Domain\Appointments\Actions\RunAppointmentTimer;
use App\Domain\Calendar\AppointmentState;
use App\Domain\People\Person;
use Carbon\CarbonImmutable;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Termíny v rozhovoru se zákazníkem s povolením oblasti (#344) na úrovni akce: brána nastaví
 * strop verdiktu s rozsahem zákazníka tahu a `Actions::run` ho vynutí. Nástroje termínů zapojí
 * #345; tady strop staví {@see GateCeiling} stejně jako brána, přes tah to hlídá
 * `GrantedAppointmentsTurnTest`.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('podržení zaměření ve volném čase: bez povolení oblasti se provede a čeká na řemeslníka, s povolením je rovnou domluvené', function (bool $granted, Verdict $verdict, Outcome $outcome, array $events) {
    $scene = Appointments::scene();
    GrantedAreas::install($granted, onlyFor: $scene->customerId);

    $hold = $scene->hold(GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId), Appointments::slot('2026-11-11 09:00'));

    // Proveď a oznam = provede se a řemeslník dostane zprávu z brány; bez povolení se provede rovnou
    // jako žádost, která čeká na řemeslníka (rozhodnutí manažera G1 k #345: žádný návrh „smím podržet?“).
    expect(app(RiskPolicy::class)->decideFor($scene->assistant(), HoldAppointment::class, [new Target(Person::ref($scene->customerId), Relation::Subject)])->verdict)->toBe($verdict)
        ->and($hold->outcome)->toBe($outcome)
        ->and(array_column($scene->events(), 'type'))->toBe($events);
    if ($granted) {
        // Zakladatel k PR #348: „Rovnou domluvený (Doporučeno)“; řemeslník ho může zrušit.
        expect($scene->load(Appointments::id($hold))->state)->toBe(AppointmentState::Agreed)
            ->and($hold->data['state'])->toBe('agreed')
            ->and(Appointments::ok($scene->cancel($scene->tradesman(), Appointments::id($hold)))->data['state'])->toBe('cancelled');
    } else {
        expect($scene->load(Appointments::id($hold))->state)->toBe(AppointmentState::AwaitingTradesman)
            ->and(CarbonImmutable::parse($hold->data['hold_expires_at'])->eq(Appointments::at('2026-11-10 12:00')))->toBeTrue();
    }
})->with([
    'bez povolení oblasti' => [false, Verdict::Execute, Outcome::Ok, ['appointment.requested']],
    's povolením oblasti' => [true, Verdict::ExecuteAndNotify, Outcome::Ok, ['appointment.requested', 'appointment.agreed']],
]);

it('pod stropem s povolením jiného typu bez vlastního povolení parťák nepodrží: nevznikne termín domluvený bez povolení', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId, onlyType: ProposeAppointmentTime::class);

    // Review #348, kolo 2, L2: strana by z podržení pod stropem s povolením udělala domluvu.
    $hold = $scene->hold(GateCeiling::under($scene->assistant(), ProposeAppointmentTime::class, $scene->customerId), Appointments::slot('2026-11-11 09:00'));

    expect([$hold->outcome, $hold->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and($scene->events('appointment.'))->toBe([]);
});

it('bez stropu (mimo bránu) podrží parťák zaměření jako dřív: čeká na řemeslníka', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true);

    expect($scene->load($scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00')))->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('povolení v rozsahu zákazníka A: parťák navrhne jiný čas zákazníkovi A, zákazníkovi B ne', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $a->customerId);
    $ofA = $a->held($a->assistant(), Appointments::slot('2026-11-11 09:00'));
    $ofB = $b->held($b->assistant(), Appointments::slot('2026-11-11 13:00'));

    $forB = $b->propose(GateCeiling::under($b->assistant(), ProposeAppointmentTime::class, $b->customerId), $ofB, Appointments::slot('2026-11-12 13:00'));
    $forA = $a->propose(GateCeiling::under($a->assistant(), ProposeAppointmentTime::class, $a->customerId), $ofA, Appointments::slot('2026-11-12 09:00'));

    expect([$forB->outcome, $forB->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and($forA->outcome)->toBe(Outcome::Ok)
        ->and($b->load($ofB)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($a->load($ofA)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('zákazník B, který tvrdí, že jde o zákazníka A, povolení zákazníka A nedostane: akce jiného zákazníka, než rozsahu stropu, se neprovede', function (?string $onlyFor) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $onlyFor === 'A' ? $a->customerId : null);
    $ofA = $a->held($a->assistant(), Appointments::slot('2026-11-11 09:00'));

    // Rozsah je zákazník tahu (B), termín z argumentu modelu patří zákazníkovi A.
    $result = $b->propose(GateCeiling::under($b->assistant(), ProposeAppointmentTime::class, $b->customerId), $ofA, Appointments::slot('2026-11-12 09:00'));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($a->load($ofA)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($a->events('appointment.agreed'))->toBe([]);
})->with([
    'povolení jen pro zákazníka A' => ['A'],
    'povolení pro všechny zákazníky' => [null],
]);

it('parťák s povolením navrhne jiný čas za řemeslníka; termín pak čeká na zákazníka', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $result = $scene->propose(GateCeiling::under($scene->assistant(), ProposeAppointmentTime::class, $scene->customerId), $id, Appointments::slot('2026-11-11 13:00'));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('přesun domluveného termínu čeká na zákazníka, ať ho navrhne parťák s povolením, nebo řemeslník; zákazník nový čas potvrdí sám', function (Closure $proposer) {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $moved = Appointments::id(Appointments::ok($scene->propose($proposer($scene), $original, Appointments::slot('2026-11-11 13:00'))));

    // Review #348, kolo 2, B1: zákazník nesmí skončit vázaný časem, který nepotvrdil.
    expect($scene->load($moved)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($scene->load($original)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->confirm($scene->tradesman(), $moved)->data['code'] ?? null)->toBe('transition_not_allowed')
        ->and(Appointments::ok($scene->confirm($scene->customer(), $moved))->data['state'])->toBe('agreed')
        ->and($scene->load($original)->end_reason?->value)->toBe('superseded');
})->with([
    'parťák s povolením oblasti' => [fn (Appointments $s) => GateCeiling::under($s->assistant(), ProposeAppointmentTime::class, $s->customerId)],
    'řemeslník' => [fn (Appointments $s) => $s->tradesman()],
]);

it('bez povolení parťák domluvený termín nepřesune: přesun nevznikne a původní platí', function (Closure $assistant, string $code) {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = $scene->propose($assistant($scene), $original, Appointments::slot('2026-11-11 13:00'));

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, $code])
        ->and($scene->events('appointment.requested'))->toHaveCount(1)
        ->and($scene->load($original)->state)->toBe(AppointmentState::Agreed);
})->with([
    'pod stropem brány (navrhni)' => [fn (Appointments $s) => GateCeiling::under($s->assistant(), ProposeAppointmentTime::class, $s->customerId), VerdictCeiling::ABOVE_CEILING],
    'mimo bránu' => [fn (Appointments $s) => $s->assistant(), 'transition_not_allowed'],
]);

it('parťák ani s povolením nepotvrdí termín, který by uvolnil jiné čekající podržení: srážku rozhodne řemeslník', function (string $confirmed) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true);
    $ids = [
        'A' => $a->held($a->customer(), Appointments::slot('2026-11-11 09:00')),
        'B' => $b->held($b->assistant(), Appointments::slot('2026-11-11 09:00')),
    ];
    $scene = $confirmed === 'A' ? $a : $b;

    $result = $scene->confirm(GateCeiling::under($scene->assistant(), ConfirmAppointment::class, $scene->customerId), $ids[$confirmed]);

    // Potvrzení za řemeslníka je bez oblasti, takže ho strop nepustí. Srážku při potvrzení nabídky, kterou Bára potvrdit
    // smí, drží `AcceptOfferedTimeTest`.
    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and($a->load($ids['A'])->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($b->load($ids['B'])->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($a->events('appointment.agreed'))->toBe([]);
})->with([
    'pozdější podržení (B)' => ['B'],
    'dřívější podržení (A)' => ['A'],
]);

/** Termín zákazníka scény v 13:00: čekající podržení, nebo domluvený (návrh pak založí přesun). */
dataset('nabízený termín', [
    'čekající podržení' => [fn (Appointments $s) => $s->held($s->assistant(), Appointments::slot('2026-11-11 13:00'))],
    'domluvený termín (přesun)' => [fn (Appointments $s) => $s->agreed(Appointments::slot('2026-11-11 13:00'))],
]);

it('parťák s povolením nenabídne čas, jehož potvrzení by uvolnilo čekající podržení jiného zákazníka; volný čas nabídne', function (Closure $offered) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $a->customerId);
    $holdOfB = $b->held($b->customer(), Appointments::slot('2026-11-11 09:00'));
    $id = $offered($a);
    $before = [$a->load($id)->state, $a->load($id)->version, count($a->events())];
    $assistant = GateCeiling::under($a->assistant(), ProposeAppointmentTime::class, $a->customerId);

    $over = $a->propose($assistant, $id, Appointments::slot('2026-11-11 09:00'));

    // Zakladatel 3. 11. 2026: srážku dvou zákazníků parťák nerozhodne sám, ani s povolením (#352).
    expect([$over->outcome, $over->data['code'] ?? null])->toBe([Outcome::Rejected, 'collides_with_hold'])
        ->and($b->load($holdOfB)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and([$a->load($id)->state, $a->load($id)->version, count($a->events())])->toBe($before);

    $free = Appointments::ok($a->propose($assistant, $id, Appointments::slot('2026-11-11 11:00')));

    expect($a->load(Appointments::id($free))->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($b->load($holdOfB)->state)->toBe(AppointmentState::AwaitingTradesman);
})->with('nabízený termín');

it('řemeslník čas přes čekající podržení jiného zákazníka nabídne jako dřív: srážku tím rozhodl sám', function (Closure $offered) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $a->customerId);
    $holdOfB = $b->held($b->customer(), Appointments::slot('2026-11-11 09:00'));
    $id = $offered($a);

    $offer = Appointments::ok($a->propose($a->tradesman(), $id, Appointments::slot('2026-11-11 09:00')));

    expect($a->load(Appointments::id($offer))->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($b->load($holdOfB)->state)->toBe(AppointmentState::AwaitingTradesman);
})->with('nabízený termín');

it('akce termínu spouštěné systémem deklarují zákazníka: pod stropem zákazníka B termín zákazníka A neuvolní', function (Closure $action) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true);
    $id = $a->held($a->assistant(), Appointments::slot('2026-11-11 09:00'));

    $result = app(Actions::class)->run(GateCeiling::under($b->assistant(), ProposeAppointmentTime::class, $b->customerId), $action($id));

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::OUTSIDE_SCOPE])
        ->and($a->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
})->with([
    'prohraná srážka' => [fn (string $id) => new ReleaseLostHold($id, $id)],
    'přesun se zrušeným původním' => [fn (string $id) => new ReleaseOrphanedReschedule($id)],
    'časovač termínu' => [fn (string $id) => new RunAppointmentTimer($id, 'release_unconfirmed')],
]);

/** Nabídka řemeslníka zákazníkovi B na středu 9:00, která čeká na zákazníka. */
dataset('nabídka řemeslníka B', [
    'nový termín' => [fn (Appointments $b) => $b->held($b->tradesman(), Appointments::slot('2026-11-11 09:00'))],
    'přesun domluveného termínu' => [fn (Appointments $b) => Appointments::id(Appointments::ok(
        $b->propose($b->tradesman(), $b->agreed(Appointments::slot('2026-11-12 09:00')), Appointments::slot('2026-11-11 09:00')),
    ))],
]);

it('parťák s povolením pro zákazníka A nezabere čas, který řemeslník nabídl zákazníkovi B: srážku rozhodne řemeslník a nabídka B platí', function (Closure $path, array $expected, Closure $offer) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $a->customerId);
    $offerOfB = $offer($b);
    $before = [$b->load($offerOfB)->state, $b->load($offerOfB)->version];

    $result = $path($a);

    // Review #348, kolo 3, B1: podržení čeká na řemeslníka, návrh i potvrzení se odmítnou.
    expect([$result->outcome, $result->data['code'] ?? $result->data['state'] ?? null])->toBe($expected)
        ->and([$b->load($offerOfB)->state, $b->load($offerOfB)->version])->toBe($before)
        ->and($before[0])->toBe(AppointmentState::AwaitingCustomer)
        ->and(Appointments::ok($b->confirm($b->customer(), $offerOfB))->data['state'])->toBe('agreed');
})->with([
    'podržení' => [
        fn (Appointments $a) => $a->hold(GateCeiling::under($a->assistant(), HoldAppointment::class, $a->customerId), Appointments::slot('2026-11-11 09:00')),
        [Outcome::Ok, 'awaiting_tradesman'],
    ],
    'návrh času' => [
        fn (Appointments $a) => $a->propose(GateCeiling::under($a->assistant(), ProposeAppointmentTime::class, $a->customerId), $a->held($a->assistant(), Appointments::slot('2026-11-11 13:00')), Appointments::slot('2026-11-11 09:00')),
        [Outcome::Rejected, 'collides_with_hold'],
    ],
    'potvrzení' => [
        fn (Appointments $a) => $a->confirm(GateCeiling::under($a->assistant(), ConfirmAppointment::class, $a->customerId), $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'))),
        [Outcome::Rejected, VerdictCeiling::ABOVE_CEILING],
    ],
])->with('nabídka řemeslníka B');

it('podržení prohraje srážku s čekající nabídkou jen rozhodnutím řemeslníka, parťák s povolením ho tak neuvolní', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true);
    $offerOfB = $b->held($b->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $ofA = $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'));

    $byAssistant = app(Actions::class)->run(GateCeiling::under($a->assistant(), ReleaseLostHold::class, $a->customerId), new ReleaseLostHold($ofA, $offerOfB));

    // Review #348, kolo 4: srážku dvou zákazníků rozhoduje řemeslník (rozhodnutí manažera z „proste idealni asistent“).
    expect([$byAssistant->outcome, $byAssistant->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and($a->load($ofA)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(Appointments::ok(CompanyActions::run($a->company, new ReleaseLostHold($ofA, $offerOfB), actor: $a->tradesman()))->data['state'])->toBe('released')
        ->and($a->load($ofA)->end_reason?->value)->toBe('lost_collision')
        ->and($b->load($offerOfB)->state)->toBe(AppointmentState::AwaitingCustomer);
});
