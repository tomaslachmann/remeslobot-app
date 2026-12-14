<?php

use App\Domain\Actions\Outcome;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\EndedTimeMessage\EndedTimeMessageCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Zrušení termínu z věty řemeslníka a vrácení omylu (#1602, story #1597 UC-4). Se zprávou zákazníkovi
 * (`cancel_appointment`) vznikne karta (zakladatel 25. 11. 2026: „Karta bez Face ID (Doporučeno)“) a po schválení se
 * termín zruší a zpráva odejde; omyl, o kterém zákazník neví (`cancel_mistaken_appointment`), Bára zruší sama bez zprávy
 * a v deníku zůstane krok (zakladatel 25. 11. 2026: „Sama na výslovný pokyn (Doporučeno)“), ale jen když to jde doložit:
 * termín zapsaný jako domluvený mimo aplikaci, nebo zákazník, kterému není kam napsat (review #1792 S1). Který termín a
 * znění zprávy pozná model (tady fake); kód hlídá jeho slova, stav, začátek, čas ve zprávě a že zákazník o termínu neví. Přes šev: tah řemeslníka s fake modelem, schválení karty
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

/**
 * Omyl bez zprávy: Bára zavolá `cancel_mistaken_appointment` nad `$id` (`$calls`krát v jednom tahu, jako obnovený tah).
 * Vrátí první řádek výsledku posledního volání a jestli je to chyba.
 *
 * @return array{0: string, 1: bool}
 */
function cancelMistakeTurn(mixed $test, string $id, string $said = 'zapsal omylem', int $calls = 1): array
{
    $call = fn (int $n) => fn () => Reply::withToolCall(CancelMistakenAppointmentTool::NAME, ['said' => $said, 'appointment_id' => $id], id: 'call_mistake_'.$n);
    $model = TradesmanTurns::ask($test->scene, 'Nováka ve středu jsem zapsal omylem, zruš to.', [...array_map($call, range(1, $calls)), Reply::withText('Hotovo.')]);
    $results = ReplyTurns::results($model);
    Turns::drainEvents();
    [$result, $error] = end($results);

    return [explode("\n\n", $result)[0], $error];
}

/** Termín, který řemeslník zapsal jako domluvený mimo aplikaci (#1598): zákazník z aplikace nic nedostal. */
function cancelOutsideApp(mixed $test, string $local): string
{
    $id = Appointments::id(CompanyActions::run($test->scene->company, new RecordAgreedAppointment($test->scene->jobId, AppointmentKind::Survey, [Appointments::slot($local)]), 'test:outside-'.$local, $test->scene->tradesman()));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($id, 'termín zapsaný mimo aplikaci z přípravy testu');

    return $id;
}

/** Termín zapsaný mimo aplikaci, ke kterému čeká připomínka den předem s ID termínu v klíči. */
function cancelRemindedOutsideApp(mixed $test): string
{
    $id = cancelOutsideApp($test, '2026-11-11 12:00');
    cancelToldMessage($test, 'Připomínám zítřejší termín.', ['idempotency_key' => AppointmentMessageKey::of('turn:call', $id)]);

    return $id;
}

/** Termín zapsaný mimo aplikaci; na „kdy přijedete?“ mu Bára odpověděla časem s tvrzením termínu. */
function cancelToldInReply(mixed $test): string
{
    $id = cancelOutsideApp($test, '2026-11-11 12:00');
    cancelToldMessage($test, 'Přijedu ve středu ve 12.', ['claims' => json_encode([['kind' => 'appointment', 'appointment_id' => $id]], JSON_THROW_ON_ERROR)]);

    return $id;
}

/**
 * Odchozí zpráva zákazníkovi v místnosti scény, která čeká na odeslání.
 *
 * @param  array<string, mixed>  $columns  klíč nebo tvrzení zprávy
 */
function cancelToldMessage(mixed $test, string $body, array $columns): void
{
    People::run($test->scene->company, new InsertRow('room_messages', [
        'id' => (string) Str::uuid7(), 'company_id' => $test->scene->company->id, 'room_id' => HoldTurns::room($test->scene),
        'direction' => 'outbound', 'author_kind' => 'assistant', 'channel' => 'sms', 'body' => $body,
        'status' => 'queued', 'initiated_by' => 'reply', 'dispatch_after' => now()->addHour(), 'local_date' => '2026-11-09', 'send_window' => 'company',
        ...$columns,
    ]));
}

/** Nabídka řemeslníka, kterou pak zapsal jako domluvenou mimo aplikaci (cesta `offered()`). */
function cancelOfferRecordedAgreed(mixed $test): string
{
    $offered = $test->scene->held($test->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    Appointments::ok(CompanyActions::run($test->scene->company, new RecordAgreedAppointment($test->scene->jobId, appointmentId: $offered), 'test:offered-agreed', $test->scene->tradesman()));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($offered, 'nabídka z přípravy testu');

    return $offered;
}

/** @return int kroky „termín zrušený“ v deníku firmy */
function cancelSteps(mixed $test): int
{
    return CompanyContext::run($test->scene->company->id, fn () => AssistantStep::query()->where('result->change', 'appointment_cancelled')->count());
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

    expect([$result, $error])->toBe([CancelAppointmentTool::READY, false])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->subject_id)->toBe(HoldTurns::room($this->scene))
        ->and($cards[0]->payload['text'])->toContain('Zruším domluvený termín '.cancelledTime())
        ->and($cards[0]->payload['text'])->not->toContain('Dobrý den')
        ->and($cards[0]->payload['command']['input']['steps'][0]['input']['previous_parts'])->toHaveCount(1)
        ->and($cards[0]->payload['command']['input']['steps'][1]['input']['text'])->toContain('Dobrý den, '.cancelledTime().' to bohužel nestihnu, termín ruším. Omlouvám se.')
        ->and(array_column($cards[0]->payload['command']['input']['steps'], 'type'))->toBe(['cancel_for_tradesman', 'ended_time_message'])
        ->and(array_column(Dossiers::of($this->scene->company, CueSubject::ROOM, $cards[0]->subject_id)['open_items']['waiting_for_tradesman'], 'message_if_approved', 'id')[$cards[0]->id])->toBe($cards[0]->payload['command']['input']['steps'][1]['input']['text'])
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

it('termín, který domluvila Bára sama (navrhla ho v rozhovoru se zákazníkem), jde zrušit kartou; jako omyl ne, zákazník o něm ví', function (bool $withMessage) {
    $held = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-12 09:00'));
    Appointments::ok($this->scene->confirm($this->scene->tradesman(), $held));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($held, 'termín z přípravy testu');
    $proposer = CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->findOrFail($held)->proposed_by);

    [$result, $error] = $withMessage ? cancelTurn($this, $held) : cancelMistakeTurn($this, $held);
    if ($withMessage) {
        cancelApprove($this);
    }

    expect($proposer)->toBe(Proposer::Assistant)
        ->and($error)->toBe(! $withMessage)
        ->and($withMessage ? null : $result)->toBe($withMessage ? null : CancelMistakenAppointmentTool::CUSTOMER_KNOWS)
        ->and(cancelState($this, $held))->toBe($withMessage ? [AppointmentState::Cancelled, EndReason::Cancelled] : [AppointmentState::Agreed, null]);
})->with(['se zprávou' => true, 'omyl' => false]);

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

it('„to jsem zapsal omylem“ u termínu zapsaného mimo aplikaci: zrušeno hned bez karty a bez zprávy, v deníku krok s časem', function () {
    $outside = cancelOutsideApp($this, '2026-11-11 12:00');
    $before = count(cancelOutbound($this));

    [$result, $error] = cancelMistakeTurn($this, $outside);
    $step = CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('result->change', 'appointment_cancelled')->sole());
    $command = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', CancelMistakenAppointmentTool::DONE['cancelled'])[0])
        ->and($result)->toContain('record_agreed_appointment')
        ->and($result)->toContain('2026-11-11T12:00:00+01:00')
        ->and(cancelState($this, $outside))->toBe([AppointmentState::Cancelled, EndReason::Cancelled])
        ->and(cancelCards($this))->toBe([])
        ->and(cancelOutbound($this))->toHaveCount($before)
        ->and($step->result)->toMatchArray(['change' => 'appointment_cancelled', 'period' => ['starts_at' => '2026-11-11T12:00:00+01:00', 'ends_at' => '2026-11-11T13:00:00+01:00']])
        ->and($command)->toBe('App\Domain\Appointments\Actions\CancelMistakenAppointment');
});

it('termín potvrzený zákazníkovi nebo nabídka, o které ví: bez zprávy odmítnuto, nic se nezrušilo a Bára nabídne kartu', function (bool $offer) {
    $id = $offer ? $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00')) : $this->agreedId;
    BlindFake::knows($id, 'termín z přípravy testu');
    $before = count(cancelOutbound($this));

    [$result, $error] = cancelMistakeTurn($this, $id);

    expect([$result, $error])->toBe([CancelMistakenAppointmentTool::CUSTOMER_KNOWS, true])
        ->and($result)->toContain(CancelAppointmentTool::NAME)
        ->and(cancelState($this, $id))->toBe([$offer ? AppointmentState::AwaitingCustomer : AppointmentState::Agreed, null])
        ->and(cancelCards($this))->toBe([])
        ->and(cancelOutbound($this))->toHaveCount($before)
        ->and(cancelSteps($this))->toBe(0);
})->with(['domluvený v aplikaci' => false, 'nabídka' => true]);

it('zapsaný mimo aplikaci, ale zákazník k němu z aplikace něco dostal nebo vznikl z nabídky: bez zprávy odmítnuto', function (string $known) {
    $id = $known($this);
    $before = count(cancelOutbound($this));

    [$result, $error] = cancelMistakeTurn($this, $id);

    expect([$result, $error])->toBe([CancelMistakenAppointmentTool::CUSTOMER_KNOWS, true])
        ->and(cancelState($this, $id))->toBe([AppointmentState::Agreed, null])
        ->and(cancelOutbound($this))->toHaveCount($before)
        ->and(cancelSteps($this))->toBe(0);
})->with([
    // Připomínka den předem (`TomorrowConfirmOffer`) nese ID termínu v klíči; stav zprávy nerozhoduje.
    'připomínka den předem' => 'cancelRemindedOutsideApp',
    // Řemeslník zapsal termín po telefonu, zákazník se zeptal „kdy přijedete?“ a Bára odpověděla časem (tvrzení `appointment`).
    'Bářina odpověď s časem' => 'cancelToldInReply',
    // Nabídka (třeba z `offer_appointment`), kterou řemeslník pak zapsal jako domluvenou (`RecordAgreedAppointment::offered()`).
    'nabídka zapsaná jako domluvená' => 'cancelOfferRecordedAgreed',
]);

it('zákazník, kterému teď není kam napsat: omyl bez zprávy projde u domluveného termínu i u nabídky', function (bool $offer) {
    $id = $offer ? $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00')) : $this->agreedId;
    BlindFake::knows($id, 'termín z přípravy testu');
    People::unreachable($this->scene->customerId);

    [$result, $error] = cancelMistakeTurn($this, $id);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', CancelMistakenAppointmentTool::DONE[$offer ? 'released' : 'cancelled'])[0])
        ->and($result)->toEndWith(CancelMistakenAppointmentTool::TELL_HIM_YOURSELF)
        ->and(cancelState($this, $id))->toBe($offer ? [AppointmentState::Released, EndReason::Released] : [AppointmentState::Cancelled, EndReason::Cancelled]);
})->with(['domluvený' => false, 'nabídka' => true]);

it('obnovený tah se stejným voláním: Bára dostane hotový výsledek „už zrušený z téže zprávy“ a krok je jeden', function () {
    $outside = cancelOutsideApp($this, '2026-11-11 12:00');

    [$result, $error] = cancelMistakeTurn($this, $outside, calls: 2);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', CancelMistakenAppointmentTool::ALREADY_CANCELLED)[0])
        ->and(cancelSteps($this))->toBe(1);
});

it('druhé „zruš to“ v nové zprávě: Bára řekne, že už je zrušený, a druhý krok nevznikne', function () {
    $outside = cancelOutsideApp($this, '2026-11-11 12:00');
    cancelMistakeTurn($this, $outside);

    [$result, $error] = cancelMistakeTurn($this, $outside);

    expect([$result, $error])->toBe([sprintf(CancellableAppointment::ENDED, CancellableAppointment::ENDED_BECAUSE['cancelled']), true])
        ->and(cancelSteps($this))->toBe(1);
});

it('termín, který už proběhl nebo začal, zrušit nejde: odmítnuto s důvodem, bez karty i se zprávou', function (bool $withMessage) {
    $this->travelTo(Appointments::at('2026-11-11 09:30'));

    [$result, $error] = $withMessage ? cancelTurn($this, $this->agreedId, checked: false) : cancelMistakeTurn($this, $this->agreedId);

    expect([$result, $error])->toBe([CancellableAppointment::STARTED, true])
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
        ->and(cancelCards($this))->toBe([]);
})->with(['se zprávou' => true, 'omyl' => false]);

it('zákazník termín mezitím zrušil sám: Bára řekne, že už je zrušený', function (bool $withMessage) {
    $this->scene->cancel($this->scene->customer(), $this->agreedId);
    HoldTurns::consumers();

    [$result, $error] = $withMessage ? cancelTurn($this, $this->agreedId, checked: false) : cancelMistakeTurn($this, $this->agreedId);

    expect([$result, $error])->toBe([sprintf(CancellableAppointment::ENDED, CancellableAppointment::ENDED_BECAUSE['cancelled']), true])
        ->and($result)->toContain('zrušený')
        ->and(cancelCards($this))->toBe([]);
})->with(['se zprávou' => true, 'omyl' => false]);

it('přesunutý termín: Bára neřekne „zrušený“, ale že se přesunul, a pošle model přečíst aktuální termín', function () {
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $this->agreedId, Appointments::slot('2026-11-12 09:00'))));
    Appointments::ok($this->scene->confirm($this->scene->customer(), $moved));
    HoldTurns::consumers();

    [$result, $error] = cancelTurn($this, $this->agreedId, checked: false);

    expect(cancelState($this, $this->agreedId))->toBe([AppointmentState::Cancelled, EndReason::Superseded])
        ->and([$result, $error])->toBe([sprintf(CancellableAppointment::ENDED, CancellableAppointment::ENDED_BECAUSE['superseded']), true])
        ->and($result)->not->toContain('zrušený')
        ->and($result)->toContain('get_record')
        ->and(cancelCards($this))->toBe([]);
});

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

it('krok zprávy o zrušení zpracovaný nad platným termínem bez kroku zrušení: odmítnut, zpráva neodejde', function () {
    cancelTurn($this, $this->agreedId);
    $card = cancelCards($this)[0];
    $before = count(cancelOutbound($this));
    $approved = new ApprovedCommand($this->scene->company->id, $this->scene->workerId, $card->id, $card->payload_hash, new SubjectRef($card->subject_type, $card->subject_id), $card->payload['command']['input']['steps'][1]['input'], ['decision' => 'approve'], "proposal:{$card->id}:command:1");
    $step = app(EndedTimeMessageCommand::class);

    $result = CompanyContext::run($this->scene->company->id, fn () => $step->execute($step->actor($approved), $approved));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->reason)->toBe(EndedTimeMessageCommand::STILL_STANDS)
        ->and(cancelState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null])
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

    expect([$result, $error])->toBe([CancellableAppointment::AWAITS_HIM, true])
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

    expect([$result, $error])->toBe([CancellableAppointment::NOT_FOUND, true]);
});
