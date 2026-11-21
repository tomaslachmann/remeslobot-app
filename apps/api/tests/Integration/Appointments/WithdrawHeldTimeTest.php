<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Appointments\Actions\WithdrawHeldTime;
use App\Domain\Appointments\EndReason;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Appointments;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\CleanDatabase;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Hranice „zákazník odvolá podržený termín v rozhovoru“ (#1210, zakladatel 18. 11. 2026: „Bára uvolní a řekne to
 * (Recommended)“): Bára za zákazníka stáhne jen jeho žádost, která čeká na řemeslníka, ve verzi, kterou ověřila, stejným
 * přechodem jako zákazník přes odkaz (`withdrawn`). Domluvený termín se ruší podle dosavadních pravidel, tudy ne.
 * Přes `Actions::run` (šev `Appointments`). „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    GrantedAreas::install(false);
});

/** Bára v rozhovoru se zákazníkem `$scene`, pod stropem brány pro stažení žádosti. */
function withdrawingAssistant(Appointments $scene): Actor
{
    return GateCeiling::under($scene->assistant(), WithdrawHeldTime::class, $scene->customerId);
}

function withdrawHeldTime(Appointments $scene, Actor $actor, string $id, ?int $version = null): mixed
{
    return app(Actions::class)->run($actor, new WithdrawHeldTime($id, $version ?? $scene->load($id)->version), 'withdraw:'.$id.':'.$actor->kind->value);
}

it('Bára za zákazníka stáhne jeho čekající žádost: termín se uvolní stejně jako po stažení přes odkaz', function (Closure $holder, bool $granted) {
    $id = $this->scene->held($holder($this->scene), Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);

    $result = Appointments::ok(withdrawHeldTime($this->scene, withdrawingAssistant($this->scene), $id));

    expect($result->data['state'])->toBe('released')
        ->and([$this->scene->load($id)->state, $this->scene->load($id)->end_reason])->toBe([AppointmentState::Released, EndReason::Withdrawn])
        ->and(array_map(fn (array $event) => [$event['aggregate_id'], $event['payload']['reason']], $this->scene->events('appointment.released')))->toBe([[$id, 'withdrawn']]);
})->with([
    'podržení Báry' => [fn (Appointments $s) => $s->assistant()],
    'podržení zákazníka přes odkaz' => [fn (Appointments $s) => $s->customer()],
])->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('čekající přesun domluveného termínu Bára stáhne a původní domluvený platí dál', function () {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->customer(), $original, Appointments::slot('2026-11-12 09:00'))));

    Appointments::ok(withdrawHeldTime($this->scene, withdrawingAssistant($this->scene), $moved));

    expect([$this->scene->load($moved)->state, $this->scene->load($moved)->end_reason])->toBe([AppointmentState::Released, EndReason::Withdrawn])
        ->and($this->scene->load($original)->state)->toBe(AppointmentState::Agreed);
});

it('domluvený termín ani nabídku čekající na zákazníka Bára takhle nezruší', function (Closure $appoint, AppointmentState $state) {
    $id = $appoint($this->scene);

    $result = withdrawHeldTime($this->scene, withdrawingAssistant($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, WithdrawHeldTime::NOT_PENDING])
        ->and($this->scene->load($id)->state)->toBe($state)
        ->and($this->scene->events('appointment.cancelled'))->toBe([])
        ->and($this->scene->events('appointment.released'))->toBe([]);
})->with([
    'domluvený termín' => [fn (Appointments $s) => $s->agreed(Appointments::slot('2026-11-11 09:00')), AppointmentState::Agreed],
    'nabídka řemeslníka' => [fn (Appointments $s) => $s->held($s->tradesman(), Appointments::slot('2026-11-11 09:00')), AppointmentState::AwaitingCustomer],
]);

it('za zákazníka nestáhne nikdo, kdo nestojí na jeho straně', function (Closure $actor) {
    $id = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = withdrawHeldTime($this->scene, $actor($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, WithdrawHeldTime::NOT_PENDING])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
})->with([
    'řemeslník' => [fn (Appointments $s) => $s->tradesman()],
    'Bára za řemeslníka' => [fn (Appointments $s) => $s->assistantFor()],
    // I se stropem brány s rozsahem a povolením oblasti: strop sám Báru na stranu zákazníka nestaví (review #1266, L5).
    'Bára za řemeslníka pod stropem brány' => [function (Appointments $s) {
        GrantedAreas::install(true, onlyFor: $s->customerId);

        return GateCeiling::under($s->assistantFor(), WithdrawHeldTime::class, $s->customerId);
    }],
    'systém' => [fn (Appointments $s) => $s->system()],
]);

it('Bára bez stropu brány s rozsahem za zákazníka nestáhne nic: na zákazníka rozhovoru ji váže jen strop', function (Closure $actor) {
    $id = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = withdrawHeldTime($this->scene, $actor($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, WithdrawHeldTime::NOT_PENDING])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->scene->events('appointment.released'))->toBe([]);
})->with([
    'bez stropu' => [fn (Appointments $s) => $s->assistant()],
    'strop bez rozsahu' => [fn (Appointments $s) => $s->assistant()->under(VerdictCeiling::explicit())],
]);

it('žádost, která se od ověřené verze změnila, skončí konfliktem a zůstane čekat', function () {
    $id = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $seen = $this->scene->load($id)->version;
    Appointments::ok($this->scene->propose($this->scene->customer(), $id, Appointments::slot('2026-11-12 09:00')));

    $result = withdrawHeldTime($this->scene, withdrawingAssistant($this->scene), $id, $seen);

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('žádost jiného zákazníka v rozhovoru se zákazníkem nestáhne: mimo rozsah brány', function () {
    $other = $this->scene->otherCustomer();
    $id = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = withdrawHeldTime($other, withdrawingAssistant($this->scene), $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'outside_ceiling_scope'])
        ->and($other->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('žádost jiné firmy je 404 a nic se nezmění', function () {
    $foreign = Appointments::scene(phone: '603999888');
    $id = $foreign->held($foreign->customer(), Appointments::slot('2026-11-11 09:00'));

    expect(fn () => app(Actions::class)->run(withdrawingAssistant($this->scene), new WithdrawHeldTime($id, 1), 'withdraw:foreign'))->toThrow(ModelNotFoundException::class)
        ->and($foreign->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('stažení Bárou neoznamuje konzument změn od zákazníka: větu řemeslníkovi dává nástroj, stažení přes odkaz ji dá jako dřív', function () {
    $byAssistant = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $byLink = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-12 09:00'));
    app(EventConsumers::class)->run();
    $before = count($this->scene->proposals('notice'));

    Appointments::ok(withdrawHeldTime($this->scene, withdrawingAssistant($this->scene), $byAssistant));
    app(EventConsumers::class)->run();
    $afterAssistant = count($this->scene->proposals('notice'));
    Appointments::ok($this->scene->cancel($this->scene->customer(), $byLink));
    app(EventConsumers::class)->run();

    expect($afterAssistant)->toBe($before)
        ->and(array_map(fn ($notice) => [$notice->subject_id, $notice->payload['text']], array_slice($this->scene->proposals('notice'), $before)))
        ->toBe([[$byLink, 'Zákazník svou žádost o termín stáhl.']]);
});

it('stažení za zákazníka mimo stranu aktéra volá jen WithdrawHeldTime a tu zakládá jen nástroj rozhovoru', function () {
    $callers = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains(PhpFiles::withoutComments($code), 'AppointmentStates::withdrawForCustomer(')));
    $creators = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => preg_match('~\bnew\s+WithdrawHeldTime\s*\(~', PhpFiles::withoutComments($code)) === 1));

    expect($callers)->toBe(['app/Domain/Appointments/Actions/WithdrawHeldTime.php'])
        ->and($creators)->toBe(['app/Domain/Assistant/Tools/WithdrawHeldTime/WithdrawHeldTimeTool.php']);
});
