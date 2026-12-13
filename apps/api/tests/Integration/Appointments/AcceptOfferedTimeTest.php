<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Proposer;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Appointments;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\CleanDatabase;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Hranice „zákazník přijme nabídnutý čas odpovědí v rozhovoru“ (#1083, zakladatel 15. 11. 2026: „Odpovědí
 * v rozhovoru (Recommended)“): Bára potvrdí za zákazníka jen termín, který čeká na zákazníka a jehož čas
 * řemeslník sám schválil, nebo s povolením oblasti i čas, který vybrala sama (#1615), ve verzi, kterou ověřila. Přes `Actions::run` (šev `Appointments`).
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    GrantedAreas::install(false);
});

/** Bára v rozhovoru se zákazníkem `$scene`, pod stropem brány pro tento typ akce. */
function acceptingAssistant(Appointments $scene): Actor
{
    return GateCeiling::under($scene->assistant(), AcceptOfferedTime::class, $scene->customerId);
}

function acceptOffer(Appointments $scene, Actor $actor, string $id, ?int $version = null): mixed
{
    return app(Actions::class)->run($actor, new AcceptOfferedTime($id, $version ?? $scene->load($id)->version), 'accept:'.$id.':'.$actor->kind->value);
}

/** Podržení zákazníka, které řemeslník přesunul na jiný čas: čeká na zákazníka (jako po „Jiném čase“, #1073). */
function movedByTradesman(Appointments $scene): string
{
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 09:00')));

    return $id;
}

it('Bára potvrdí za zákazníka čas, který řemeslník sám schválil: termín je domluvený', function (Closure $offer, bool $granted) {
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);
    $id = $offer($this->scene);

    $result = Appointments::ok(acceptOffer($this->scene, acceptingAssistant($this->scene), $id));

    expect($result->data['state'])->toBe('agreed')
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(array_column($this->scene->events('appointment.agreed'), 'aggregate_id'))->toBe([$id]);
})->with([
    'přesun podržení řemeslníkem' => [fn (Appointments $s) => movedByTradesman($s)],
    'nabídka řemeslníka' => [fn (Appointments $s) => $s->held($s->tradesman(), Appointments::slot('2026-11-12 09:00'))],
])->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('zákazník přes odkaz přijme nabídnutý čas stejně', function () {
    $id = movedByTradesman($this->scene);

    Appointments::ok(acceptOffer($this->scene, $this->scene->customer(), $id));

    expect($this->scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('podržení čekající na řemeslníka Bára za zákazníka nepotvrdí', function (Closure $holder) {
    $id = $this->scene->held($holder($this->scene), Appointments::slot('2026-11-11 09:00'));

    $result = acceptOffer($this->scene, acceptingAssistant($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'transition_not_allowed'])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->scene->events('appointment.agreed'))->toBe([]);
})->with([
    'podržení Báry' => [fn (Appointments $s) => $s->assistant()],
    'podržení zákazníka přes odkaz' => [fn (Appointments $s) => $s->customer()],
]);

/** Čas, který Bára vybrala sama s povolením oblasti a čeká na zákazníka: podržení za řemeslníka, nebo jiný čas. */
function baraChosenTimes(): array
{
    return [
        'jiný čas Báry v rozhovoru se zákazníkem' => [function (Appointments $s) {
            $id = $s->held($s->assistant(), Appointments::slot('2026-11-11 09:00'));
            Appointments::ok($s->propose(GateCeiling::under($s->assistant(), ProposeAppointmentTime::class, $s->customerId), $id, Appointments::slot('2026-11-12 09:00')));

            return $id;
        }],
        'podržení Bárou za řemeslníka' => [fn (Appointments $s) => $s->held(GateCeiling::under($s->assistantFor(), HoldAppointment::class, $s->customerId), Appointments::slot('2026-11-12 09:00'))],
        'jiný čas Bárou za řemeslníka' => [function (Appointments $s) {
            $id = $s->held($s->customer(), Appointments::slot('2026-11-11 09:00'));
            Appointments::ok($s->propose(GateCeiling::under($s->assistantFor(), ProposeAppointmentTime::class, $s->customerId), $id, Appointments::slot('2026-11-12 09:00')));

            return $id;
        }],
    ];
}

it('čas, který Bára vybrala sama, s platným povolením oblasti na „ano“ zákazníka potvrdí: domluvený, původ „vybrala Bára“ (#1615)', function (Closure $choose) {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId);
    $id = $choose($this->scene);
    expect([$this->scene->load($id)->proposed_by, $this->scene->load($id)->state])->toBe([Proposer::Assistant, AppointmentState::AwaitingCustomer]);

    Appointments::ok(acceptOffer($this->scene, acceptingAssistant($this->scene), $id));

    expect([$this->scene->load($id)->proposed_by, $this->scene->load($id)->state])->toBe([Proposer::Assistant, AppointmentState::Agreed])
        ->and(array_column($this->scene->events('appointment.agreed'), 'aggregate_id'))->toBe([$id]);
})->with(baraChosenTimes());

it('po odvolání povolení čas, který Bára vybrala sama, za zákazníka nepotvrdí (#1083); zákazník přes odkaz ano', function (Closure $choose) {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId);
    $id = $choose($this->scene);
    GrantedAreas::install(false);

    $result = acceptOffer($this->scene, acceptingAssistant($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, AcceptOfferedTime::NOT_OFFERED])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($this->scene->events('appointment.agreed'))->toBe([]);

    // Zákazník přes odkaz čas potvrdí sám: termín je domluvený a původ zůstává „vybrala Bára“.
    Appointments::ok($this->scene->confirm($this->scene->customer(), $id));

    expect([$this->scene->load($id)->proposed_by, $this->scene->load($id)->state])->toBe([Proposer::Assistant, AppointmentState::Agreed]);
})->with(baraChosenTimes());

it('čas, který po Báře schválil řemeslník (schválený příkaz bez povolení), zůstane zapsaný jako jeho a Bára ho za zákazníka potvrdí', function () {
    $id = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($this->scene->propose($this->scene->assistantFor()->under(VerdictCeiling::explicit()), $id, Appointments::slot('2026-11-12 09:00')));

    expect($this->scene->load($id)->proposed_by)->toBe(Proposer::Tradesman);

    Appointments::ok(acceptOffer($this->scene, acceptingAssistant($this->scene), $id));

    expect($this->scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('za zákazníka nepotvrdí nikdo, kdo nestojí na jeho straně', function (Closure $actor) {
    $id = movedByTradesman($this->scene);

    $result = acceptOffer($this->scene, $actor($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, AcceptOfferedTime::NOT_OFFERED])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
})->with([
    'řemeslník' => [fn (Appointments $s) => $s->tradesman()],
    'Bára za řemeslníka' => [fn (Appointments $s) => $s->assistantFor()],
    'systém' => [fn (Appointments $s) => $s->system()],
]);

it('Bára bez stropu brány s rozsahem za zákazníka nepotvrdí nic: na zákazníka rozhovoru ji váže jen strop', function (Closure $actor) {
    // Konzument nebo schválený odložený příkaz parťáka by jinak potvrdil čas kteréhokoli zákazníka firmy (review #1089 L2, kolo 2 L1).
    $id = movedByTradesman($this->scene);

    $result = acceptOffer($this->scene, $actor($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, AcceptOfferedTime::NOT_OFFERED])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($this->scene->events('appointment.agreed'))->toBe([]);
})->with([
    'bez stropu' => [fn (Appointments $s) => $s->assistant()],
    'strop bez rozsahu' => [fn (Appointments $s) => $s->assistant()->under(VerdictCeiling::explicit())],
]);

it('přesun domluveného termínu řemeslníkem: Bára potvrdí nový čas a původní termín skončí jako nahrazený', function () {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $original, Appointments::slot('2026-11-12 09:00'))));

    Appointments::ok(acceptOffer($this->scene, acceptingAssistant($this->scene), $moved));

    expect($this->scene->load($moved)->state)->toBe(AppointmentState::Agreed)
        ->and([$this->scene->load($original)->state, $this->scene->load($original)->end_reason])->toBe([AppointmentState::Cancelled, EndReason::Superseded]);
});

it('přesun, jehož původní termín mezitím zrušili, Bára nepotvrdí', function () {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $original, Appointments::slot('2026-11-12 09:00'))));
    Appointments::ok($this->scene->cancel($this->scene->customer(), $original));

    $result = acceptOffer($this->scene, acceptingAssistant($this->scene), $moved);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'original_cancelled'])
        ->and($this->scene->load($moved)->state)->not->toBe(AppointmentState::Agreed)
        ->and(array_column($this->scene->events('appointment.agreed'), 'aggregate_id'))->toBe([$original]);
});

it('termín, který se od ověřené verze změnil, skončí konfliktem a zůstane čekat', function () {
    $id = movedByTradesman($this->scene);
    $seen = $this->scene->load($id)->version;
    Appointments::ok($this->scene->propose($this->scene->tradesman(), $id, Appointments::slot('2026-11-13 09:00')));

    $result = acceptOffer($this->scene, acceptingAssistant($this->scene), $id, $seen);

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('termín jiného zákazníka v rozhovoru se zákazníkem nepotvrdí: mimo rozsah brány', function () {
    $other = $this->scene->otherCustomer();
    $id = movedByTradesman($other);

    $result = acceptOffer($other, acceptingAssistant($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'outside_ceiling_scope'])
        ->and($other->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('termín jiné firmy je 404 a nic se nezmění', function () {
    $foreign = Appointments::scene(phone: '603999888');
    $id = movedByTradesman($foreign);

    expect(fn () => app(Actions::class)->run(acceptingAssistant($this->scene), new AcceptOfferedTime($id, 1), 'accept:foreign'))->toThrow(ModelNotFoundException::class)
        ->and($foreign->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('čas, který mezitím drží jiný čekající termín, Bára nepotvrdí: srážku rozhodne řemeslník', function () {
    $id = movedByTradesman($this->scene);
    $other = $this->scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-12 09:30'));

    $result = acceptOffer($this->scene, acceptingAssistant($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'collides_with_hold'])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('domluva Bárou věta o změně od zákazníka nemá: zprávu řemeslníkovi dává nástroj', function () {
    $id = movedByTradesman($this->scene);
    $before = count($this->scene->changeTexts());

    Appointments::ok(acceptOffer($this->scene, acceptingAssistant($this->scene), $id));
    app(EventConsumers::class)->run();

    expect($this->scene->changeTexts())->toHaveCount($before)
        ->and($this->scene->proposals('notice'))->toBe([]);
});

it('cestu do domluveného za zákazníka mimo stranu aktéra volá jen AcceptOfferedTime a tu zakládá jen nástroj rozhovoru', function () {
    $callers = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains(PhpFiles::withoutComments($code), 'AppointmentStates::acceptOffer(')));
    $creators = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => preg_match('~\bnew\s+AcceptOfferedTime\s*\(~', PhpFiles::withoutComments($code)) === 1));

    expect($callers)->toBe(['app/Domain/Appointments/Actions/AcceptOfferedTime.php'])
        ->and($creators)->toBe(['app/Domain/Assistant/Tools/ConfirmOfferedTime/ConfirmOfferedTimeTool.php']);
});
