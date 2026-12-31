<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\MovableAppointment;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Přesun termínu z věty řemeslníka (#1601, story #1597 UC-3). Se zprávou zákazníkovi (`reschedule_appointment`) vznikne
 * karta (zakladatel 25. 11. 2026: „Karta bez Face ID (Doporučeno)“); po schválení nový čas čeká na zákazníka a původní
 * platí, dokud ho zákazník nepotvrdí. Schválení dohodou o termínech je v `AppointmentCardByAgreementTest`; přesun
 * domluvený mimo aplikaci (`record_agreed_reschedule`, #1913) je v `RecordAgreedRescheduleToolTest`. Který termín a čas
 * myslí, pozná model (tady fake); kód hlídá jeho slova, stav, volno a čas ve zprávě. Přes šev: tah řemeslníka s fake modelem, schválení karty a konzumenti
 * událostí. Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je pondělí 9. 11. 2026 10:00, domluvený termín středa 9:00.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    // I hodiny databáze: podle nich zpráva po souhlasu v noci čeká na ráno a test by jinak závisel na skutečné hodině.
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->agreedId = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($this->agreedId, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
});

const RESCHEDULE_DRAFT = 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?';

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
        'said' => 'přesuň', 'appointment_id' => $id, 'parts' => RESCHEDULE_PARTS, 'text' => RESCHEDULE_DRAFT, ...$input,
    ], id: 'call_reschedule');
    $model = TradesmanTurns::ask($test->scene, 'Nováka přesuň na čtvrtek na deset.', [$call, ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Hotovo.')]);
    [[$result, $error]] = ReplyTurns::results($model);
    Turns::drainEvents();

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

/** Začátek termínu `$id`, čtený v kontextu firmy (části termínu chrání RLS). */
function rescheduleStartsAt(mixed $test, string $id): CarbonImmutable
{
    return CompanyContext::run($test->scene->company->id, fn () => Appointment::query()->findOrFail($id)->startsAt());
}

/** @return list<Proposal> karty schválení firmy podle vzniku; stejný čas (zastavené hodiny testu) rozhodne id */
function rescheduleCards(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderBy('created_at')->orderBy('id')->get()->all());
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
        ->and($cards[0]->payload['text'])->toContain('Domluvený termín '.rescheduleSpoken('2026-11-11 09:00').' platí, dokud zákazník nový nepotvrdí. Nabídnu termín '.rescheduleSpoken('2026-11-12 10:00').'. Ke zprávě doplním, dokdy termín potvrdit.')
        ->and($cards[0]->payload['text'])->not->toContain('Dobrý den')
        ->and($cards[0]->payload['command']['input']['steps'][0]['input']['previous_parts'])->toHaveCount(1)
        ->and(CarbonImmutable::parse($cards[0]->payload['command']['input']['steps'][0]['input']['previous_parts'][0]['starts_at'])->equalTo(Appointments::at('2026-11-11 09:00')))->toBeTrue()
        ->and($cards[0]->payload['command']['input']['steps'][1]['input']['text'])->toContain('Pan Hájek potřebuje termín přesunout.')
        ->and(array_column($cards[0]->payload['command']['input']['steps'], 'type'))->toBe(['propose_appointment_time', 'offered_time_message'])
        ->and(array_column(Dossiers::of($this->scene->company, CueSubject::ROOM, $cards[0]->subject_id)['open_items']['waiting_for_tradesman'], 'message_if_approved', 'id')[$cards[0]->id])->toBe($cards[0]->payload['command']['input']['steps'][1]['input']['text'])
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and(rescheduleOf($this, $this->agreedId))->toBeNull()
        ->and(rescheduleOutbound($this))->toHaveCount($before);
});

it('po schválení nový čas čeká na zákazníka, původní platí a odejde jedna Bářina zpráva s novým časem na pokyn řemeslníka', function () {
    rescheduleTurn($this, $this->agreedId);
    $before = count(rescheduleOutbound($this));

    $card = rescheduleApprove($this);
    $moved = rescheduleOf($this, $this->agreedId);
    $sent = array_slice(rescheduleOutbound($this), $before);

    expect($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and($moved?->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(rescheduleStartsAt($this, (string) $moved?->id)->equalTo(Appointments::at('2026-11-12 10:00')))->toBeTrue()
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->body)->toBe('Pan Hájek potřebuje termín přesunout. Hodilo by se vám '.rescheduleSpoken('2026-11-12 10:00')."?\nTermín prosím potvrďte nejpozději v úterý 10. listopadu ve 12:00.")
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

it('zákazník nereaguje: přesun má lhůtu z jediné definice (12:00 dalšího pracovního dne) a časovač jako každá nabídka, původní platí', function () {
    rescheduleTurn($this, $this->agreedId);
    rescheduleApprove($this);
    $moved = rescheduleOf($this, $this->agreedId);
    $deadline = CompanyContext::run($this->scene->company->id, fn () => app(HoldDeadline::class)->regular(CarbonImmutable::now()));

    expect($moved?->hold_expires_at?->equalTo($deadline))->toBeTrue()
        ->and($deadline->equalTo(Appointments::at('2026-11-10 12:00')))->toBeTrue()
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

it('zákazník, kterému teď není kam napsat: karta nevznikne, Bára to řemeslníkovi řekne a termín platí', function () {
    People::unreachable($this->scene->customerId);

    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: false);

    expect([$result, $error])->toBe([RescheduleAppointmentTool::UNREACHABLE, true])
        ->and(rescheduleCards($this))->toBe([])
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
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
        ->and(rescheduleStartsAt($this, $offered)->equalTo(Appointments::at('2026-11-12 10:00')))->toBeTrue()
        ->and(rescheduleState($this, $offered))->toBe([AppointmentState::AwaitingCustomer, null])
        ->and(array_slice(rescheduleOutbound($this), $before))->toHaveCount(1);
});

it('bez jeho slov z tahu karta nevznikne ani se nic nepřesune', function () {
    [$result, $error] = rescheduleTurn($this, $this->agreedId, ['said' => 'přesuň i pátek'], checked: false);

    expect([$result, $error])->toBe([HisWordsInTurn::NOT_HIS_WORDS, true])
        ->and(rescheduleCards($this))->toBe([])
        ->and(rescheduleOf($this, $this->agreedId))->toBeNull();
});

it('termín, který už začal: karta nevznikne', function () {
    Outbound::at('2026-11-11 09:30');

    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: false);

    expect([$result, $error])->toBe([MovableAppointment::STARTED, true])
        ->and(rescheduleCards($this))->toBe([])
        ->and(rescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
});

it('žádost zákazníka o přesun, která čeká na řemeslníka: Bára dostane id žádosti a radu answer_appointment_card, ne „čeká na zákazníka“', function () {
    $request = Appointments::id(Appointments::ok($this->scene->propose($this->scene->customer(), $this->agreedId, Appointments::slot('2026-11-13 09:00'))));
    HoldTurns::consumers();

    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: false);

    expect([$result, $error])->toBe([sprintf(MovableAppointment::REQUESTED, $request), true])
        ->and(rescheduleCards($this))->toBe([]);
});

it('žádost zákazníka o nový termín, která čeká na řemeslníka, se tímto nástrojem nepřesouvá', function () {
    $requested = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-12 09:00'));
    BlindFake::knows($requested, 'žádost z přípravy testu');

    [$result, $error] = rescheduleTurn($this, $requested, checked: false);

    expect([$result, $error])->toBe([MovableAppointment::AWAITS_HIM, true])
        ->and(rescheduleState($this, $requested))->toBe([AppointmentState::AwaitingTradesman, null]);
});

it('termín cizí firmy Bára nenajde a nic se nepřesune', function () {
    $foreign = Appointments::scene()->agreed(Appointments::slot('2026-11-12 09:00'));
    BlindFake::knows($foreign, 'termín cizí firmy');

    [$result, $error] = rescheduleTurn($this, $foreign, checked: false);

    expect([$result, $error])->toBe([MovableAppointment::NOT_FOUND, true])
        ->and(rescheduleCards($this))->toBe([]);
});

it('termín, který se už přesunul: Bára dostane větu o přesunutém termínu, ne o zrušení', function () {
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $this->agreedId, Appointments::slot('2026-11-13 09:00'))));
    Appointments::ok($this->scene->confirm($this->scene->customer(), $moved));
    HoldTurns::consumers();

    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: false);

    expect([$result, $error])->toBe([sprintf(MovableAppointment::ENDED, MovableAppointment::SUPERSEDED), true]);
});

it('nový čas drží čekající termín jiného zákazníka: karta nevznikne a Bára řekne čí', function () {
    $other = $this->scene->otherCustomer()->held($this->scene->tradesman(), Appointments::slot('2026-11-12 10:00'));
    HoldTurns::consumers();

    [$result, $error] = rescheduleTurn($this, $this->agreedId, checked: false);

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(explode('%s', OfferAppointmentTool::COLLIDES)[0])
        ->and($result)->toContain($other)
        ->and(rescheduleCards($this))->toBe([]);
});

it('nabídku čekající na zákazníka jde posunout přes její vlastní čas: svůj čas nedrží jako cizí', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    BlindFake::knows($offered, 'nabídka z přípravy testu');

    [$result, $error] = rescheduleTurn($this, $offered, ['parts' => [['date' => '2026-11-13', 'from_time' => '09:30', 'to_time' => null]]]);

    expect([$result, $error])->toBe([RescheduleAppointmentTool::READY, false]);
});

it('jiný čas před schválením („ne, radši pátek“): starou kartu nahradí nová a čeká jen jedna', function () {
    rescheduleTurn($this, $this->agreedId);

    [$result, $error] = rescheduleTurn($this, $this->agreedId, ['parts' => [['date' => '2026-11-13', 'from_time' => '10:00', 'to_time' => null]]]);
    $cards = rescheduleCards($this);
    $pending = array_values(array_filter($cards, fn (Proposal $card) => $card->status === ProposalStatus::Pending));

    expect([$result, $error])->toBe([CommandCards::REPLACED.' '.RescheduleAppointmentTool::READY, false])
        ->and($cards)->toHaveCount(2)
        ->and($cards[0]->status)->toBe(ProposalStatus::Withdrawn)
        ->and($pending)->toHaveCount(1)
        ->and($pending[0]->payload['text'])->toContain('Nabídnu termín '.rescheduleSpoken('2026-11-13 10:00'));
});

it('nový čas, který už začal nebo uplynul: karta nevznikne', function () {
    [$result, $error] = rescheduleTurn($this, $this->agreedId, ['parts' => [['date' => '2026-11-09', 'from_time' => '08:00', 'to_time' => null]]], checked: false);

    expect([$result, $error])->toBe([MovableAppointment::PASSED, true])
        ->and(rescheduleCards($this))->toBe([]);
});

it('nový čas uplyne mezi kartou a schválením: karta selže, nic se nepřesune ani neodejde', function () {
    rescheduleTurn($this, $this->agreedId, ['parts' => [['date' => '2026-11-09', 'from_time' => '14:00', 'to_time' => null]]]);
    Outbound::at('2026-11-09 14:30');
    $before = count(rescheduleOutbound($this));

    $card = rescheduleApprove($this);

    expect($card->outcome)->toBe(SettlementOutcome::Failed)
        ->and(rescheduleOf($this, $this->agreedId))->toBeNull()
        ->and(rescheduleOutbound($this))->toHaveCount($before);
});

it('lhůta přesunu má strop i začátkem původního termínu: přesun začatého termínu zákazník nepotvrdí', function () {
    Outbound::at('2026-11-10 10:00');

    rescheduleTurn($this, $this->agreedId);
    rescheduleApprove($this);
    $moved = rescheduleOf($this, $this->agreedId);

    expect($moved?->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($moved?->hold_expires_at?->equalTo(Appointments::at('2026-11-11 09:00')))->toBeTrue();
});

it('obnovený tah se stejným klíčem volání: vrátí kartu, kterou volání založilo, druhá nevznikne', function () {
    rescheduleTurn($this, $this->agreedId);
    $card = rescheduleCards($this)[0];
    $company = $this->scene->company->id;
    $turn = new AssistantTurn((string) $card->turn_id, $company, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, (string) $card->idempotency_key, Actor::assistantFor($company, $this->scene->workerId));
    $call = new ToolCall('call_reschedule', RescheduleAppointmentTool::NAME, (string) json_encode(['said' => 'přesuň', 'appointment_id' => $this->agreedId, 'parts' => RESCHEDULE_PARTS, 'text' => RESCHEDULE_DRAFT]));

    $again = app(RescheduleAppointmentTool::class)->run($call, $run);

    // Čekající karta dostane od jádra větu o čekajícím kroku s id jako každá jiná (review #2153 S1).
    expect([$again->text, $again->isError, $again->proposalId, $again->cards->waitingId])->toBe([RescheduleAppointmentTool::READY, false, $card->id, $card->id])
        ->and(rescheduleCards($this))->toHaveCount(1);
});
