<?php

use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\MovableAppointment;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Přesun termínu z věty řemeslníka (#1601, story #1597 UC-3). Se zprávou zákazníkovi (`reschedule_appointment`) vznikne
 * karta (zakladatel 25. 11. 2026: „Karta bez Face ID (Doporučeno)“); po schválení nový čas čeká na zákazníka a původní
 * platí, dokud ho zákazník nepotvrdí. Přesun domluvený mimo aplikaci (`record_agreed_reschedule`) Bára zapíše sama na
 * výslovný pokyn, bez zprávy, s krokem v deníku (cesta #1598). Který termín a čas myslí, pozná model (tady fake); kód
 * hlídá jeho slova, stav, volno a čas ve zprávě. Přes šev: tah řemeslníka s fake modelem, schválení karty a konzumenti
 * událostí. Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je pondělí 9. 11. 2026 10:00, domluvený termín středa 9:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->agreedId = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($this->agreedId, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
});

const RESCHEDULE_DRAFT = 'Dobrý den, termín bych potřeboval přesunout na {time:1}. Hodí se vám to?';

/** Čtvrtek 12. 11. 2026 10:00: nový čas z věty. */
const RESCHEDULE_PARTS = [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]];

/** Čas `$local`, jak ho řekne člověk. */
function rescheduleSpoken(string $local): string
{
    return SpokenTime::on(Appointments::at($local), Timezone::fromName(Appointments::TIMEZONE));
}

/**
 * Řemeslník napíše větu, Bára zavolá `reschedule_appointment` nad `$id` a krátce odpoví; `$checked` = kontrola zprávy
 * proti jeho slovům proběhne a projde. Vrátí první řádek výsledku nástroje a jestli je to chyba.
 *
 * @param  array<string, mixed>  $input  změny vstupu volání
 * @return array{0: string, 1: bool}
 */
function rescheduleTurn(mixed $test, string $id, array $input = [], bool $checked = true): array
{
    $call = fn () => Reply::withToolCall(RescheduleAppointmentTool::NAME, [
        'said' => 'přesuň', 'appointment_id' => $id, 'parts' => RESCHEDULE_PARTS, 'text' => RESCHEDULE_DRAFT, 'claims' => TradesmanTurns::saidClaims($test->scene), ...$input,
    ], id: 'call_reschedule');
    $model = TradesmanTurns::ask($test->scene, 'Nováka přesuň na čtvrtek na deset.', [$call, ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Hotovo.')]);
    [[$result, $error]] = ReplyTurns::results($model);
    Turns::drainEvents();

    return [explode("\n\n", $result)[0], $error];
}

/**
 * Přesun domluvený mimo aplikaci: Bára zavolá `record_agreed_reschedule` nad `$id` (`$calls`krát v jednom tahu, jako
 * obnovený tah). Vrátí první řádek výsledku posledního volání a jestli je to chyba.
 *
 * @param  list<array<string, mixed>>  $parts
 * @return array{0: string, 1: bool}
 */
function rescheduleAgreedTurn(mixed $test, string $id, array $parts = RESCHEDULE_PARTS, int $calls = 1): array
{
    $call = fn (int $n) => fn () => Reply::withToolCall(RecordAgreedRescheduleTool::NAME, ['said' => 'domluvili jsme', 'appointment_id' => $id, 'parts' => $parts], id: 'call_moved_'.$n);
    $model = TradesmanTurns::ask($test->scene, 'S Novákem jsme se domluvili, přesuň to na čtvrtek na deset.', [...array_map($call, range(1, $calls)), Reply::withText('Hotovo.')]);
    $results = ReplyTurns::results($model);
    Turns::drainEvents();
    [$result, $error] = end($results);

    return [explode("\n\n", $result)[0], $error];
}

/** @return array{0: AppointmentState, 1: ?EndReason} stav termínu a důvod konce */
function rescheduleState(mixed $test, string $id): array
{
    $appointment = $test->scene->load($id);

    return [$appointment->state, $appointment->end_reason];
}

/** Přesun termínu `$id` (termín, který ho nahrazuje), nebo `null`. */
function rescheduleOf(mixed $test, string $id): ?Appointment
{
    return CompanyContext::run($test->scene->company->id, fn () => Appointment::query()->where('replaces_appointment_id', $id)->first());
}

/** @return list<Proposal> karty schválení firmy */
function rescheduleCards(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return list<RoomMessage> odchozí zprávy firmy */
function rescheduleOutbound(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('created_at')->get()->all());
}

/** Řemeslník kartu schválí ťuknutím a exekutor ji provede. */
function rescheduleApprove(mixed $test): Proposal
{
    $card = rescheduleCards($test)[0];
    Proposals::answer($test->scene->company, $test->scene->workerId, $card->id, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();

    return Proposals::load($test->scene->company, $card->id);
}

it('„přesuň Nováka na čtvrtek 10:00“, volno: karta se zněním a oběma časy; původní platí a nic neodešlo', function () {
    $before = count(rescheduleOutbound($this));

    [$result, $error] = rescheduleTurn($this, $this->agreedId);
    $cards = rescheduleCards($this);

    expect([$result, $error])->toBe([RescheduleAppointmentTool::READY, false])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->subject_id)->toBe(HoldTurns::room($this->scene))
        ->and($cards[0]->payload['text'])->toContain('Domluvený termín '.rescheduleSpoken('2026-11-11 09:00').' platí, dokud zákazník nový nepotvrdí. Nabídnu termín '.rescheduleSpoken('2026-11-12 10:00'))
        ->and($cards[0]->payload['text'])->toContain('„Dobrý den, termín bych potřeboval přesunout na '.rescheduleSpoken('2026-11-12 10:00').'. Hodí se vám to?“')
        ->and(array_column($cards[0]->payload['command']['input']['steps'], 'type'))->toBe(['propose_appointment_time', 'offered_time_message'])
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and(rescheduleOf($this, $this->agreedId))->toBeNull()
        ->and(rescheduleOutbound($this))->toHaveCount($before);
});

it('po schválení nový čas čeká na zákazníka, původní platí a odejde jedna zpráva s novým časem jako zpráva řemeslníka', function () {
    rescheduleTurn($this, $this->agreedId);
    $before = count(rescheduleOutbound($this));

    $card = rescheduleApprove($this);
    $moved = rescheduleOf($this, $this->agreedId);
    $sent = array_slice(rescheduleOutbound($this), $before);

    expect($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and($moved?->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($moved?->startsAt()->equalTo(Appointments::at('2026-11-12 10:00')))->toBeTrue()
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->body)->toBe('Dobrý den, termín bych potřeboval přesunout na '.rescheduleSpoken('2026-11-12 10:00').'. Hodí se vám to?')
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and($sent[0]->approved_by)->toBe($this->scene->workerId);
});

it('zákazník nový čas potvrdí: původní termín je nahrazený a nový domluvený', function () {
    rescheduleTurn($this, $this->agreedId);
    rescheduleApprove($this);
    $moved = rescheduleOf($this, $this->agreedId);

    Appointments::ok($this->scene->confirm($this->scene->customer(), (string) $moved?->id));

    expect(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Cancelled, EndReason::Superseded])
        ->and(rescheduleState($this, (string) $moved?->id))->toBe([AppointmentState::Agreed, null]);
});

it('zákazník nový čas odmítne: původní platí a řemeslník dostane oznámení o změně', function () {
    rescheduleTurn($this, $this->agreedId);
    rescheduleApprove($this);
    $moved = (string) rescheduleOf($this, $this->agreedId)?->id;

    Appointments::ok($this->scene->decline($this->scene->customer(), $moved));
    HoldTurns::consumers();

    expect(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and(rescheduleState($this, $moved))->toBe([AppointmentState::Released, EndReason::Declined])
        ->and(array_column($this->scene->changeTexts(), 0))->toContain($moved);
});

it('zákazník nereaguje: přesun má lhůtu a časovač čekání na zákazníka jako každá nabídka, původní platí', function () {
    rescheduleTurn($this, $this->agreedId);
    rescheduleApprove($this);
    $moved = rescheduleOf($this, $this->agreedId);

    expect($moved?->hold_expires_at)->not->toBeNull()
        ->and($moved?->timer)->not->toBeNull()
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
});

it('nový čas obsazený domluveným termínem: karta nevznikne a Bára nabídne volno', function () {
    $this->scene->agreed(Appointments::slot('2026-11-12 10:00'));
    HoldTurns::consumers();

    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: false);

    expect([$result, $error])->toBe([OfferAppointmentTool::TIME_TAKEN, true])
        ->and(rescheduleCards($this))->toBe([]);
});

it('nový čas, který se kryje jen s původním časem téhož termínu, je volný', function () {
    [$result, $error] = rescheduleTurn($this, $this->agreedId, ['parts' => [['date' => '2026-11-11', 'from_time' => '09:30', 'to_time' => null]]]);

    expect([$result, $error])->toBe([RescheduleAppointmentTool::READY, false]);
});

it('termín mezitím zrušený: při vzniku karty to Bára řekne, mezi kartou a schválením karta selže a nic neodejde', function (bool $beforeCard) {
    if ($beforeCard) {
        $this->scene->cancel($this->scene->customer(), $this->agreedId);
        HoldTurns::consumers();
    }
    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: ! $beforeCard);
    if (! $beforeCard) {
        $this->scene->cancel($this->scene->customer(), $this->agreedId);
        HoldTurns::consumers();
    }
    $before = count(rescheduleOutbound($this));
    $card = $beforeCard ? null : rescheduleApprove($this);

    expect($beforeCard ? [$result, $error] : $card?->outcome)->toBe($beforeCard ? [sprintf(MovableAppointment::ENDED, 'Ten termín už je zrušený.'), true] : SettlementOutcome::Failed)
        ->and(rescheduleOf($this, $this->agreedId))->toBeNull()
        ->and(rescheduleOutbound($this))->toHaveCount($before);
})->with(['před kartou' => true, 'mezi kartou a schválením' => false]);

it('zákazník, kterému teď není kam napsat: karta nevznikne a Bára nabídne zápis přesunu jako domluveného', function () {
    People::unreachable($this->scene->customerId);

    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: false);

    expect([$result, $error])->toBe([RescheduleAppointmentTool::UNREACHABLE, true])
        ->and($result)->toContain(RecordAgreedRescheduleTool::NAME)
        ->and(rescheduleCards($this))->toBe([]);
});

it('přesun, který už čeká na zákazníka: druhý přesun původního nejde, Bára dostane id čekajícího', function () {
    $pending = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $this->agreedId, Appointments::slot('2026-11-13 09:00'))));
    HoldTurns::consumers();

    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: false);

    expect([$result, $error])->toBe([sprintf(MovableAppointment::PENDING, $pending), true])
        ->and(rescheduleCards($this))->toBe([]);
});

it('nabídka čekající na zákazníka: karta „změním na“, po schválení má nový čas a odejde zpráva', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    BlindFake::knows($offered, 'nabídka z přípravy testu');
    $before = count(rescheduleOutbound($this));

    rescheduleTurn($this, $offered);
    $text = rescheduleCards($this)[0]->payload['text'];
    $card = rescheduleApprove($this);

    expect($text)->toContain('Nabídku termínu '.rescheduleSpoken('2026-11-13 09:00').' změním na termín '.rescheduleSpoken('2026-11-12 10:00'))
        ->and($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and($this->scene->load($offered)->startsAt()->equalTo(Appointments::at('2026-11-12 10:00')))->toBeTrue()
        ->and(rescheduleState($this, $offered))->toBe([AppointmentState::AwaitingCustomer, null])
        ->and(array_slice(rescheduleOutbound($this), $before))->toHaveCount(1);
});

it('bez jeho slov z tahu karta nevznikne ani se nic nepřesune', function (bool $card) {
    [$result, $error] = $card ? rescheduleTurn($this, $this->agreedId, ['said' => 'přesuň i pátek'], checked: false) : [null, null];
    if (! $card) {
        $call = fn () => Reply::withToolCall(RecordAgreedRescheduleTool::NAME, ['said' => 'přesuň i pátek', 'appointment_id' => $this->agreedId, 'parts' => RESCHEDULE_PARTS], id: 'call_moved');
        [[$result, $error]] = ReplyTurns::results(TradesmanTurns::ask($this->scene, 'S Novákem domluveno, přesuň to na čtvrtek.', [$call, Reply::withText('Dobře.')]));
    }

    expect([explode("\n\n", (string) $result)[0], $error])->toBe([HisWordsInTurn::NOT_HIS_WORDS, true])
        ->and(rescheduleOf($this, $this->agreedId))->toBeNull();
})->with(['karta' => true, 'domluvený' => false]);

it('přesun domluvený mimo aplikaci: původní nahrazený, nový domluvený, zákazníkovi nic a v deníku krok s novým časem', function () {
    $before = count(rescheduleOutbound($this));

    [$result, $error] = rescheduleAgreedTurn($this, $this->agreedId);
    $moved = rescheduleOf($this, $this->agreedId);
    $step = CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('result->change', 'appointment_agreed')->sole());

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', RecordAgreedRescheduleTool::RECORDED)[0])
        ->and($result)->toContain('2026-11-12T10:00:00+01:00')
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Cancelled, EndReason::Superseded])
        ->and(rescheduleState($this, (string) $moved?->id))->toBe([AppointmentState::Agreed, null])
        ->and(rescheduleCards($this))->toBe([])
        ->and(rescheduleOutbound($this))->toHaveCount($before)
        ->and($step->result)->toMatchArray(['change' => 'appointment_agreed', 'period' => ['starts_at' => '2026-11-12T10:00:00+01:00', 'ends_at' => '2026-11-12T11:00:00+01:00']]);
});

it('obnovený tah se stejným voláním přesunu domluveného: hotový výsledek a jeden přesun', function () {
    [$result, $error] = rescheduleAgreedTurn($this, $this->agreedId, calls: 2);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', RecordAgreedRescheduleTool::ALREADY_RECORDED)[0])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->where('replaces_appointment_id', $this->agreedId)->count()))->toBe(1);
});

it('přesun domluvený mimo aplikaci na obsazený čas: nic se nezapíše a Bára nabídne volno', function () {
    $this->scene->agreed(Appointments::slot('2026-11-12 10:00'));
    HoldTurns::consumers();

    [$result, $error] = rescheduleAgreedTurn($this, $this->agreedId);

    expect([$result, $error])->toBe([RecordAgreedAppointmentTool::TIME_TAKEN, true])
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and(rescheduleOf($this, $this->agreedId))->toBeNull();
});

it('termín, který už začal: přesunout nejde kartou ani jako domluvený', function (bool $card) {
    $this->travelTo(Appointments::at('2026-11-11 09:30'));

    [$result, $error] = $card ? rescheduleTurn($this, $this->agreedId, checked: false) : rescheduleAgreedTurn($this, $this->agreedId);

    expect([$result, $error])->toBe([MovableAppointment::STARTED, true])
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
})->with(['karta' => true, 'domluvený' => false]);
