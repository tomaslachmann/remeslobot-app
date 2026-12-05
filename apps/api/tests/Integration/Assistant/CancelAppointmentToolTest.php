<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Proposer;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
 * Zrušení termínu z věty řemeslníka a vrácení omylu (#1602, story #1597 UC-4): `cancel_appointment`. Se zprávou zákazníkovi
 * vznikne karta (zakladatel 25. 11. 2026: „Karta bez Face ID (Doporučeno)“) a po schválení se termín zruší a zpráva
 * odejde; omyl, o kterém zákazník neví, Bára zruší sama bez zprávy a v deníku zůstane krok (zakladatel 25. 11. 2026:
 * „Sama na výslovný pokyn (Doporučeno)“). Který termín, jestli o něm zákazník ví a znění zprávy pozná model (tady
 * fake); kód hlídá jeho slova, stav, začátek a čas ve zprávě. Přes šev: tah řemeslníka s fake modelem, schválení karty
 * a konzumenti událostí. Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je pondělí 9. 11. 2026 10:00.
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

const CANCEL_DRAFT = 'Dobrý den, {time:1} to bohužel nestihnu, termín ruším. Omlouvám se.';

/** Středa 11. 11. 2026 9:00, jak ji řekne člověk. */
function cancelledTime(): string
{
    return SpokenTime::on(Appointments::at('2026-11-11 09:00'), Timezone::fromName(Appointments::TIMEZONE));
}

/**
 * Řemeslník napíše `$text`, Bára zavolá `cancel_appointment` nad `$id` a krátce odpoví; `$checked` = kontrola zprávy proti
 * jeho slovům proběhne a projde. Vrátí první řádek výsledku nástroje a jestli je to chyba.
 *
 * @param  array<string, mixed>  $input  změny vstupu volání
 * @return array{0: string, 1: bool}
 */
function cancelTurn(mixed $test, string $id, array $input = [], bool $checked = true, string $text = 'Nováka ve středu zruš, nestihnu to.'): array
{
    $call = fn () => Reply::withToolCall(CancelAppointmentTool::NAME, [
        'said' => 'zruš', 'appointment_id' => $id, 'text' => CANCEL_DRAFT, 'claims' => TradesmanTurns::saidClaims($test->scene), ...$input,
    ], id: 'call_cancel');
    $model = TradesmanTurns::ask($test->scene, $text, [$call, ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Hotovo.')]);
    [[$result, $error]] = ReplyTurns::results($model);
    Turns::drainEvents();

    return [explode("\n\n", $result)[0], $error];
}

/** Omyl bez zprávy: `text` null, prázdné `claims`. */
function cancelMistakeTurn(mixed $test, string $id, string $said = 'zapsal omylem'): array
{
    return cancelTurn($test, $id, ['said' => $said, 'text' => null, 'claims' => []], checked: false, text: 'Nováka ve středu jsem zapsal omylem, zruš to.');
}

/** @return array{0: AppointmentState, 1: ?EndReason} stav termínu a důvod konce */
function cancelState(mixed $test, string $id): array
{
    $appointment = CompanyContext::run($test->scene->company->id, fn () => Appointment::query()->findOrFail($id));

    return [$appointment->state, $appointment->end_reason];
}

/** @return list<Proposal> karty schválení firmy */
function cancelCards(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return list<RoomMessage> odchozí zprávy firmy po přípravě testu */
function cancelOutbound(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('created_at')->get()->all());
}

/** Řemeslník kartu schválí ťuknutím a exekutor ji provede. */
function cancelApprove(mixed $test): Proposal
{
    $card = cancelCards($test)[0];
    Proposals::answer($test->scene->company, $test->scene->workerId, $card->id, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();

    return Proposals::load($test->scene->company, $card->id);
}

it('„Nováka ve středu zruš, nestihnu to“: karta se zněním a časem, termín do schválení platí a nic neodešlo', function () {
    $before = count(cancelOutbound($this));

    [$result, $error] = cancelTurn($this, $this->agreedId);
    $cards = cancelCards($this);

    expect([$result, $error])->toBe([ProposeDecision::PENDING, false])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->subject_id)->toBe(HoldTurns::room($this->scene))
        ->and($cards[0]->payload['text'])->toContain('Zruším domluvený termín '.cancelledTime())
        ->and($cards[0]->payload['text'])->toContain('„Dobrý den, '.cancelledTime().' to bohužel nestihnu, termín ruším. Omlouvám se.“')
        ->and(array_column($cards[0]->payload['command']['input']['steps'], 'type'))->toBe(['cancel_for_tradesman', 'ended_time_message'])
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and(cancelOutbound($this))->toHaveCount($before);
});

it('po schválení je domluvený termín zrušený (stav, nic se nemaže) a zákazníkovi odejde zpráva s časem jako zpráva řemeslníka', function () {
    $before = count(cancelOutbound($this));
    cancelTurn($this, $this->agreedId);

    $card = cancelApprove($this);
    $sent = array_slice(cancelOutbound($this), $before);

    expect($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Cancelled, EndReason::Cancelled])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->room_id)->toBe(HoldTurns::room($this->scene))
        ->and($sent[0]->body)->toBe('Dobrý den, '.cancelledTime().' to bohužel nestihnu, termín ruším. Omlouvám se.')
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and($sent[0]->approved_by)->toBe($this->scene->workerId);
});

it('termín, který domluvila Bára sama (navrhla ho v rozhovoru se zákazníkem), jde zrušit kartou se zprávou i jako omyl', function (bool $withMessage) {
    $held = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-12 09:00'));
    Appointments::ok($this->scene->confirm($this->scene->tradesman(), $held));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($held, 'termín z přípravy testu');
    $proposer = CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->findOrFail($held)->proposed_by);

    [, $error] = $withMessage ? cancelTurn($this, $held) : cancelMistakeTurn($this, $held);
    if ($withMessage) {
        cancelApprove($this);
    }

    expect($proposer)->toBe(Proposer::Assistant)
        ->and($error)->toBeFalse()
        ->and(cancelState($this, $held))->toBe([AppointmentState::Cancelled, EndReason::Cancelled]);
})->with(['se zprávou' => true, 'omyl' => false]);

it('s povolenou oblastí termínů se zrušení se zprávou neprovede, model dostane pravdivý důvod a tah nepadá', function () {
    $tool = app(CancelAppointmentTool::class);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    $input = ['said' => 'zruš', 'appointment_id' => $this->agreedId, 'text' => CANCEL_DRAFT, 'claims' => []];
    $outcome = $tool->run(new ToolCall('call_granted', CancelAppointmentTool::NAME, json_encode($input, JSON_THROW_ON_ERROR)), $run);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(CancelAppointmentTool::NO_DIRECT_MESSAGE)
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
});

it('nabídka čekající na zákazníka: karta „stáhnu nabídku“, po schválení se uvolní a zpráva odejde', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    BlindFake::knows($offered, 'nabídka z přípravy testu');
    $before = count(cancelOutbound($this));

    cancelTurn($this, $offered);
    $text = cancelCards($this)[0]->payload['text'];
    $card = cancelApprove($this);

    expect($text)->toContain('Stáhnu nabídku termínu')
        ->and($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and(cancelState($this, $offered))->toBe([AppointmentState::Released, EndReason::Released])
        ->and(array_slice(cancelOutbound($this), $before))->toHaveCount(1);
});

it('„to jsem zapsal omylem“: zrušeno hned bez karty a bez zprávy, v deníku krok appointment_cancelled s časem', function () {
    $before = count(cancelOutbound($this));

    [$result, $error] = cancelMistakeTurn($this, $this->agreedId);
    $step = CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('result->change', 'appointment_cancelled')->sole());
    $command = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', CancelAppointmentTool::CANCELLED)[0])
        ->and($result)->toContain('2026-11-11T09:00:00+01:00')
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Cancelled, EndReason::Cancelled])
        ->and(cancelCards($this))->toBe([])
        ->and(cancelOutbound($this))->toHaveCount($before)
        ->and($step->result)->toMatchArray(['change' => 'appointment_cancelled', 'period' => ['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']])
        ->and($command)->toBe('App\Domain\Appointments\Actions\CancelMistakenAppointment');
});

it('omyl u nabídky bez odeslané zprávy: uvolněno bez zprávy', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    BlindFake::knows($offered, 'nabídka z přípravy testu');

    [, $error] = cancelMistakeTurn($this, $offered);

    expect($error)->toBeFalse()
        ->and(cancelState($this, $offered))->toBe([AppointmentState::Released, EndReason::Released]);
});

it('druhé „zruš to“ u téhož termínu: Bára řekne, že už je zrušený, a druhý krok nevznikne', function () {
    cancelMistakeTurn($this, $this->agreedId);
    $model = TradesmanTurns::ask($this->scene, 'Nováka ve středu jsem zapsal omylem, zruš to.', [
        Reply::withToolCall(CancelAppointmentTool::NAME, ['said' => 'zapsal omylem', 'appointment_id' => $this->agreedId, 'text' => null, 'claims' => []], id: 'call_again'),
        Reply::withText('Už je zrušený.'),
    ]);
    [[$result, $error]] = ReplyTurns::results($model);

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(explode('%s', CancelAppointmentTool::ENDED)[0])
        ->and(CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('result->change', 'appointment_cancelled')->count()))->toBe(1);
});

it('termín, který už proběhl nebo začal, zrušit nejde: odmítnuto s důvodem, bez karty i se zprávou', function (bool $withMessage) {
    $this->travelTo(Appointments::at('2026-11-11 09:30'));

    [$result, $error] = $withMessage ? cancelTurn($this, $this->agreedId, checked: false) : cancelMistakeTurn($this, $this->agreedId);

    expect([$result, $error])->toBe([CancelAppointmentTool::STARTED, true])
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and(cancelCards($this))->toBe([]);
})->with(['se zprávou' => true, 'omyl' => false]);

it('zákazník termín mezitím zrušil sám: Bára řekne, že už je zrušený', function (bool $withMessage) {
    $this->scene->cancel($this->scene->customer(), $this->agreedId);
    HoldTurns::consumers();

    [$result, $error] = $withMessage ? cancelTurn($this, $this->agreedId, checked: false) : cancelMistakeTurn($this, $this->agreedId);

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(explode('%s', CancelAppointmentTool::ENDED)[0])
        ->and($result)->toContain('"end_reason":"cancelled"')
        ->and(cancelCards($this))->toBe([]);
})->with(['se zprávou' => true, 'omyl' => false]);

it('zákazník zruší mezi kartou a schválením: karta skončí selháním a zpráva neodejde', function () {
    cancelTurn($this, $this->agreedId);
    $this->scene->cancel($this->scene->customer(), $this->agreedId);
    HoldTurns::consumers();
    $before = count(cancelOutbound($this));

    $card = cancelApprove($this);

    expect($card->outcome)->toBe(SettlementOutcome::Failed)
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Cancelled, EndReason::Cancelled])
        ->and(cancelOutbound($this))->toHaveCount($before);
});

it('termín začne mezi kartou a schválením: karta skončí selháním, termín platí a zpráva neodejde', function () {
    cancelTurn($this, $this->agreedId);
    $before = count(cancelOutbound($this));
    $this->travelTo(Appointments::at('2026-11-11 09:05'));

    $card = cancelApprove($this);

    expect($card->outcome)->toBe(SettlementOutcome::Failed)
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and(cancelOutbound($this))->toHaveCount($before);
});

it('žádost zákazníka, která čeká na řemeslníka, se zrušením neodmítá', function () {
    $requested = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-12 09:00'));
    BlindFake::knows($requested, 'žádost z přípravy testu');

    [$result, $error] = cancelMistakeTurn($this, $requested);

    expect([$result, $error])->toBe([CancelAppointmentTool::AWAITS_HIM, true])
        ->and(cancelState($this, $requested))->toBe([AppointmentState::AwaitingTradesman, null]);
});

it('bez jeho slov z tahu se nic nezruší ani karta nevznikne', function () {
    [$result, $error] = cancelMistakeTurn($this, $this->agreedId, said: 'zruš i pátek');

    expect([$result, $error])->toBe([HisWordsInTurn::NOT_HIS_WORDS, true])
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
});

it('zákazník, kterému teď není kam napsat: karta nevznikne a Bára nabídne zrušení bez zprávy', function () {
    People::unreachable($this->scene->customerId);

    [$result, $error] = cancelTurn($this, $this->agreedId, checked: false);

    expect([$result, $error])->toBe([CancelAppointmentTool::UNREACHABLE, true])
        ->and(cancelCards($this))->toBe([])
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
});

it('zpráva bez místa pro čas kartu nezaloží: čas doplňuje kód, ne model', function () {
    [$result, $error] = cancelTurn($this, $this->agreedId, ['text' => 'Dobrý den, ve středu v 9 to nestihnu.'], checked: false);

    expect($error)->toBeTrue()
        ->and($result)->toContain('{time:1}')
        ->and(cancelCards($this))->toBe([]);
});

it('neznámý termín: nic se nezruší', function () {
    $unknown = '0193a7c4-0000-7000-8000-000000000001';
    BlindFake::knows($unknown, 'vymyšlené id termínu');

    [$result, $error] = cancelMistakeTurn($this, $unknown);

    expect([$result, $error])->toBe([CancelAppointmentTool::NOT_FOUND, true]);
});
