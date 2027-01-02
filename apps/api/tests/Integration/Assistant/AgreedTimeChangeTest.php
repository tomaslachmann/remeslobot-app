<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\CancelForCustomer;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Actions\RescheduleForCustomer;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Assistant\FollowUp\LeftWaiting\OriginalStands\OriginalStandsTemplate;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Tools\AgreedTime\Cancel\CancelAgreedTimeTool;
use App\Domain\Assistant\Tools\AgreedTime\Change\ChangeAppointmentTimeTool;
use App\Domain\Assistant\Tools\AgreedTime\VisitOfTurn;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Zákazník v rozhovoru zruší nebo přesune domluvený termín (#1605, zakladatel 25. 11. 2026: „Vyřídí sama (Doporučeno)“:
 * „zrušení provede; u přesunu nabídne dva volné časy a nový čas potvrdí řemeslník; původní termín platí do potvrzení“).
 * Že zákazník ruší nebo chce jiný čas a který termín myslí, posoudí model, tady fake. Přes šev: tah zákazníka s fake
 * modelem, odpověď řemeslníka na kartě, konzumenti událostí; hranice akcí přes `Actions::run`. „Teď“ je pondělí
 * 9. 11. 2026 10:00, domluvený termín středa 11. 11. 2026 9:00, nový čas čtvrtek 12. 11. 9:00.
 */
uses(CleanDatabase::class);

const AGREED_AT = '2026-11-11T09:00:00+01:00';

const AGREED_PHONE = '777123456';

/** Věta řemeslníkovi o přesunu s časem původního termínu (review #1779, S1). */
const AGREED_NOTICE = 'Zákazník chce přesunout domluvený termín ve středu 11. listopadu v 9:00. Původní termín platí, dokud přesun nepotvrdíš.';

/** Šablona zákazníkovi po odmítnutém nebo vypršelém přesunu (review #1779, S2). */
const AGREED_STANDS = 'Nový čas nevyšel, původní termín ve středu 11. listopadu v 9:00 platí dál. Řemeslník se vám ozve sám.';

/** Nový čas přesunu: čtvrtek 12. 11. 9:00–10:00. */
const AGREED_MOVED_TO = [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']];

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene(phone: AGREED_PHONE);
    $this->room = HoldTurns::room($this->scene);
    GrantedAreas::install(false);
});

afterEach(fn () => HoldTurns::repair());

/** Tah: zákazník napíše `$text`, Bára zavolá nástroj `$tool` se vstupem `$input` a odpoví. Vrátí výstup volání. */
function agreedTimeTurn(mixed $test, string $text, string $tool, array $input, AssistantMode $mode = AssistantMode::Customer): ToolOutcome
{
    Rooms::sms($test->scene->company, AGREED_PHONE, $text);
    RecordingDecision::forget();
    // Hovor nemá reply_customer, mozek odpoví textem.
    $answer = $mode === AssistantMode::Phone ? [Reply::withText('Hotovo.'), ReplyTurns::forcedFails()] : [ReplyTurns::call('Vyřídila jsem to.', id: 'call_reply_agreed'), ReplyTurns::checkPasses()];
    FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_agreed'), ...$answer]);
    Turns::run($test->scene->company, $test->room, $mode);
    Turns::drainEvents();

    return RecordingDecision::output('call_agreed');
}

/** Vstup `change_appointment_time` na čtvrtek 9:00. */
function agreedTimeMove(string $startsAt = AGREED_AT, ?string $jobId = null): array
{
    return ['starts_at' => $startsAt, 'job_id' => $jobId, 'parts' => AGREED_MOVED_TO];
}

/** @return list<array{string, string, mixed}> návrhy firmy od `$from`-tého: druh, subjekt a text (u otázky druh obsahu) */
function agreedTimeProposals(Appointments $scene, int $from = 0): array
{
    return array_slice(CompanyContext::run($scene->company->id, fn () => Proposal::query()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Proposal $p) => [$p->type, $p->subject_type, $p->payload['text'] ?? $p->payload['kind'] ?? null])->all()), $from);
}

/** @return list<string> šablony zpráv v místnosti zákazníka */
function agreedTimeTemplates(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => DB::table('room_messages')->where('room_id', $test->room)->whereNotNull('template')->orderBy('created_at')->pluck('template')->all());
}

/** @return list<string> texty šablony `$template` v místnosti zákazníka */
function agreedTimeBodies(mixed $test, string $template): array
{
    return CompanyContext::run($test->scene->company->id, fn () => DB::table('room_messages')->where('room_id', $test->room)->where('template', $template)->pluck('body')->all());
}

/** Domluvený termín ve středu 9:00: domluvený v aplikaci, nebo zapsaný řemeslníkem jako domluvený mimo ni (#1598). */
function agreedTimeOriginal(mixed $test, bool $outside = false): string
{
    $slot = Appointments::slot('2026-11-11 09:00');
    $scene = $test->scene;

    return $outside
        ? Appointments::id(CompanyActions::run($scene->company, new RecordAgreedAppointment($scene->jobId, AppointmentKind::Survey, [$slot]), 'test:agreed-outside', $scene->tradesman()))
        : $scene->agreed($slot);
}

/** Podklad kontroly odpovědi o tom, co se v tahu stalo u řemeslníka. */
function agreedTimeReached(): array
{
    return array_values(array_filter(ReplyTurns::checkedClaims(ReplyTurns::checkCalls(app(FakeModel::class))[0]), fn (array $claim) => $claim['kind'] === ClaimCheck::REACHED_TRADESMAN));
}

/** Přesun ze čtvrtka v tahu; vrátí ID původního termínu, přesunu a karty řemeslníka. */
function agreedTimeMovedInTurn(mixed $test, bool $outside = false, AssistantMode $mode = AssistantMode::Customer): array
{
    $original = agreedTimeOriginal($test, $outside);
    Turns::drainEvents();
    $result = agreedTimeTurn($test, 'Tak ten čtvrtek v devět.', ChangeAppointmentTimeTool::NAME, agreedTimeMove(), $mode);
    expect($result->isError)->toBeFalse();
    $moved = HoldTurns::facts($result)['appointment_id'];
    $card = CompanyContext::run($test->scene->company->id, fn () => (string) Proposal::query()->where('type', 'question')->where('payload->appointment_id', $moved)->value('id'));

    return [$original, $moved, $card];
}

it('„o termínech mi nedávej vědět“: termín je zrušený a Bára se nedozví, že řemeslník dostal zprávu', function () {
    agreedTimeOriginal($this, false);
    Turns::drainEvents();
    Rules::id(Rules::agree($this->scene->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'log', 'about' => 'appointments']));

    $text = agreedTimeTurn($this, 'Ruším to, nepřijeďte.', CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null])->text;

    expect($text)->toStartWith('Domluvený termín je zrušený. Napiš')->toContain(TurnNotice::UNTOLD)->not->toContain('a řemeslník dostal zprávu');
});

it('„ruším to“ u domluveného: termín je zrušený, řemeslník dostane jednu větu a čekající přesun se uvolní s ním', function (bool $granted, bool $outside) {
    $id = agreedTimeOriginal($this, $outside);
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $id, Appointments::slot('2026-11-12 09:00'))));
    Turns::drainEvents();
    $before = count(agreedTimeProposals($this->scene));
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);

    $result = agreedTimeTurn($this, 'Ruším to, nepřijeďte.', CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null]);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute')
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(TurnNotice::saying(CancelAgreedTimeTool::CANCELLED, true, CancelAgreedTimeTool::TOLD))
        ->and(HoldTurns::facts($result))->toBe(['appointment_id' => $id, 'state' => 'cancelled', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]])
        ->and([$this->scene->load($id)->state, $this->scene->load($id)->end_reason])->toBe([AppointmentState::Cancelled, EndReason::Cancelled])
        ->and([$this->scene->load($moved)->state, $this->scene->load($moved)->end_reason])->toBe([AppointmentState::Released, EndReason::OriginalCancelled])
        ->and(agreedTimeProposals($this->scene, $before))->toBe([['notice', 'appointment', 'Zákazník zrušil domluvený termín.']])
        ->and(Turns::handoffs($this->scene->company))->toBe([])
        ->and(agreedTimeReached())->toBe([['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => CancelAgreedTimeTool::REACHED, 'parts' => [['starts_at' => AGREED_AT, 'ends_at' => '2026-11-11T10:00:00+01:00']]]]]);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true])->with(['v aplikaci' => false, 'mimo aplikaci (#1598)' => true]);

it('druhé „ruším to“ v dalším tahu: Bára se dozví, že termín už je zrušený, a nic nevznikne', function () {
    $id = agreedTimeOriginal($this);
    agreedTimeTurn($this, 'Ruším to, nepřijeďte.', CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null]);
    $before = count(agreedTimeProposals($this->scene));

    $result = agreedTimeTurn($this, 'Tak to opravdu ruším.', CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null]);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(sprintf(VisitOfTurn::CANCELLED, $id))
        ->and(agreedTimeProposals($this->scene, $before))->toBe([]);
});

it('obnovený tah po pádu: zrušení ani přesun se neprovedou podruhé a karta i věta vzniknou jednou', function (string $tool, array $input, string $done, array $kinds) {
    agreedTimeOriginal($this);
    Turns::drainEvents();
    $before = count(agreedTimeProposals($this->scene));
    Rooms::sms($this->scene->company, AGREED_PHONE, 'Ve středu to nepůjde.');
    FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_resumed'), ReplyTurns::call('Vyřídila jsem to.', id: 'call_reply_resumed'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('proposals');

    expect(fn () => Turns::run($this->scene->company, $this->room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    RecordingDecision::forget();
    Turns::run($this->scene->company, $this->room);
    Turns::drainEvents();

    expect(RecordingDecision::output('call_resumed')->text)->toStartWith($done)
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(count($kinds))
        ->and(array_column(agreedTimeProposals($this->scene, $before), 0))->toBe($kinds);
})->with([
    'zrušení' => [CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null], TurnNotice::saying(CancelAgreedTimeTool::CANCELLED, true, CancelAgreedTimeTool::TOLD), ['notice']],
    'přesun' => [ChangeAppointmentTimeTool::NAME, agreedTimeMove(), ChangeAppointmentTimeTool::MOVED, ['question', 'notice']],
]);

it('zrušení v hovoru (režim phone) jde stejnou cestou', function () {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    PhoneTestMode::register();
    FakeModel::swap([Reply::withToolCall(CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null], id: 'call_phone'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);

    Turns::run($this->scene->company, $this->room, AssistantMode::Phone);

    expect(RecordingDecision::output('call_phone')->text)->toStartWith(TurnNotice::saying(CancelAgreedTimeTool::CANCELLED, true, CancelAgreedTimeTool::TOLD))
        ->and($this->scene->load($id)->end_reason)->toBe(EndReason::Cancelled);
});

it('v hovoru Bára čte časy termínů slovy: podržený přesun, platný termín místo přesunutého i domluvené termíny', function () {
    PhoneTestMode::register();
    [$original, $moved, $card] = agreedTimeMovedInTurn($this, mode: AssistantMode::Phone);
    CardAnswers::answer($this->scene, $card, ['option' => 'confirm']);
    $spoken = '2026-11-12T09:00:00+01:00 (slovy: ve čtvrtek dvanáctého listopadu v devět hodin)';

    $superseded = agreedTimeTurn($this, 'Tu středu zrušte.', CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null], AssistantMode::Phone);
    $missing = agreedTimeTurn($this, 'Zrušte ten pátek.', CancelAgreedTimeTool::NAME, ['starts_at' => '2026-11-13T09:00:00+01:00', 'job_id' => null], AssistantMode::Phone);
    $again = agreedTimeTurn($this, 'Radši pátek v devět.', ChangeAppointmentTimeTool::NAME, ['starts_at' => '2026-11-12T09:00:00+01:00', 'job_id' => null, 'parts' => [['starts_at' => '2026-11-13T09:00:00+01:00', 'ends_at' => '2026-11-13T10:00:00+01:00']]], AssistantMode::Phone);

    expect($superseded->text)->toBe(sprintf(VisitOfTurn::MOVED, $original, $moved, $spoken))
        ->and($missing->text)->toBe(VisitOfTurn::NOT_AGREED.' '.sprintf(VisitOfTurn::AGREED_TIMES, $spoken))
        ->and($again->isError)->toBeFalse()
        ->and(HoldTurns::facts($again)['parts'])->toBe([['starts_at' => '2026-11-13T09:00:00+01:00', 'ends_at' => '2026-11-13T10:00:00+01:00', 'spoken' => 'v pátek třináctého listopadu v devět hodin']]);
});

it('poptávka z rozhovoru: tah, který domluvený termín zruší, jí kartu poptávky znovu nezaloží', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    FakeModel::swap([Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Oprava podlahy', 'separate_job' => false], id: 'call_enquiry'), ReplyTurns::call('Kdy by se vám hodilo zaměření?'), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $this->room);
    [$job] = HoldTurns::enquiries($scene);
    Rooms::sms($scene->company, AGREED_PHONE, 'Středa v devět.');
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $job->id));
    [$appointment] = HoldTurns::appointments($scene);
    Appointments::ok($scene->confirm($scene->tradesman(), $appointment->id));
    Turns::drainEvents();

    agreedTimeTurn($this, 'Ruším to.', CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null]);
    $cards = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('idempotency_key', 'like', 'enquiry-card:%')->pluck('idempotency_key')->all());

    expect($scene->load($appointment->id)->end_reason)->toBe(EndReason::Cancelled)
        ->and($cards)->toBe([TurnEnquiryCards::key($job->id)]);
});

it('„ve středu nemůžu“: Bára najde volné časy, vybraný čeká na řemeslníka s kartou a původní platí', function () {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Turns::drainEvents();
    Rooms::sms($this->scene->company, AGREED_PHONE, 'Ve středu nemůžu, šlo by to jindy?');
    FakeModel::swap([Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-12', 'to' => '2026-11-13'], id: 'call_slots'), ReplyTurns::call('Můžu nabídnout čtvrtek nebo pátek v 9:00.'), ReplyTurns::checkPasses()]);
    Turns::run($this->scene->company, $this->room);
    $before = count(agreedTimeProposals($this->scene));

    expect(RecordingDecision::output('call_slots')->isError)->toBeFalse()
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1);

    $result = agreedTimeTurn($this, 'Tak ten čtvrtek v devět.', ChangeAppointmentTimeTool::NAME, agreedTimeMove());
    $moved = HoldTurns::facts($result)['appointment_id'];

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute')
        ->and($result->text)->toStartWith(ChangeAppointmentTimeTool::MOVED)
        ->and(HoldTurns::facts($result))->toBe([
            'appointment_id' => $moved, 'state' => 'awaiting_tradesman',
            'original_appointment' => ['id' => $original, 'state' => 'agreed', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]],
        ])
        ->and($this->scene->load($original)->state)->toBe(AppointmentState::Agreed)
        ->and([$this->scene->load($moved)->state, $this->scene->load($moved)->replaces_appointment_id])->toBe([AppointmentState::AwaitingTradesman, $original])
        ->and(agreedTimeProposals($this->scene, $before))->toBe([['question', 'room', 'appointment_request'], ['notice', 'appointment', AGREED_NOTICE]])
        ->and(agreedTimeReached()[0]['content'])->toMatchArray(['event' => CreateAppointmentTool::REACHED, 'awaiting' => 'tradesman_confirmation', 'parts' => AGREED_MOVED_TO]);
});

it('řemeslník dostane jedinou větu o přesunu s časem původního termínu, s povolením oblasti i bez něj', function (bool $granted, bool $outside) {
    $original = agreedTimeOriginal($this, $outside);
    Turns::drainEvents();
    $before = count(agreedTimeProposals($this->scene));
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);

    $result = agreedTimeTurn($this, 'Tak ten čtvrtek v devět.', ChangeAppointmentTimeTool::NAME, agreedTimeMove());

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute')
        ->and($this->scene->load(HoldTurns::facts($result)['appointment_id'])->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->scene->load($original)->state)->toBe(AppointmentState::Agreed)
        ->and(array_values(array_filter(agreedTimeProposals($this->scene, $before), fn (array $proposal) => $proposal[0] === 'notice')))->toBe([['notice', 'appointment', AGREED_NOTICE]]);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true])->with(['v aplikaci' => false, 'mimo aplikaci (#1598)' => true]);

it('řemeslník přesun potvrdí: původní se nahradí a zákazník dostane potvrzení', function (bool $outside) {
    [$original, $moved, $card] = agreedTimeMovedInTurn($this, $outside);

    CardAnswers::answer($this->scene, $card, ['option' => 'confirm']);

    expect($this->scene->load($moved)->state)->toBe(AppointmentState::Agreed)
        ->and([$this->scene->load($original)->state, $this->scene->load($original)->end_reason])->toBe([AppointmentState::Cancelled, EndReason::Superseded])
        ->and(agreedTimeTemplates($this))->toContain(AppointmentConfirmedTemplate::NAME);
})->with(['v aplikaci' => false, 'mimo aplikaci (#1598)' => true]);

it('řemeslník přesun odmítne: původní platí a zákazník dostane jeho čas a že se mu řemeslník ozve', function (bool $outside) {
    [$original, $moved, $card] = agreedTimeMovedInTurn($this, $outside);

    CardAnswers::answer($this->scene, $card, ['option' => 'decline']);

    expect([$this->scene->load($moved)->state, $this->scene->load($moved)->end_reason])->toBe([AppointmentState::Released, EndReason::Declined])
        ->and($this->scene->load($original)->state)->toBe(AppointmentState::Agreed)
        ->and(agreedTimeBodies($this, OriginalStandsTemplate::NAME))->toBe([AGREED_STANDS])
        ->and(agreedTimeTemplates($this))->not->toContain(PrincipalWillReplyTemplate::NAME)
        ->and(agreedTimeTemplates($this))->not->toContain(AppointmentConfirmedTemplate::NAME);
})->with(['v aplikaci' => false, 'mimo aplikaci (#1598)' => true]);

it('řemeslník přesun odmítne a dohoda na zakázce termínu: zákaz „původní platí“ zastaví, povolení ho pustí i přes zákaz na člověku (#137)', function (bool $forbids) {
    [, , $card] = agreedTimeMovedInTurn($this);
    if (! $forbids) {
        Appointments::ok(Rules::agree($this->scene->company, 'never_initiate', 'person', $this->scene->customerId, Rules::COMPOSED, ['forbids' => true]));
    }
    Appointments::ok(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->scene->jobId, Rules::COMPOSED, ['forbids' => $forbids]));

    CardAnswers::answer($this->scene, $card, ['option' => 'decline']);

    expect(agreedTimeBodies($this, OriginalStandsTemplate::NAME))->toBe($forbids ? [] : [AGREED_STANDS]);
})->with(['zákaz' => true, 'povolení' => false]);

it('řemeslník přesun odmítne, ale původní termín zrušili dřív, než konzument doběhl: zákazník dostane dosavadní „ozve se vám sám“', function () {
    [$original, , $card] = agreedTimeMovedInTurn($this);
    // Konzument „ozve se vám sám“ doběhne až po zrušení původního: do té doby běží jen ostatní konzumenti.
    app()->instance(EventConsumers::class, new EventConsumers(array_filter(iterator_to_array(app()->tagged(EventsServiceProvider::CONSUMERS), false), fn (Consumer $consumer) => ! $consumer instanceof CustomerLeftWaiting), app(EventLog::class)));
    CardAnswers::answer($this->scene, $card, ['option' => 'decline']);
    Appointments::ok($this->scene->cancel($this->scene->tradesman(), $original));
    app()->forgetInstance(EventConsumers::class);
    Turns::drainEvents();

    expect($this->scene->load($original)->state)->toBe(AppointmentState::Cancelled)
        ->and(agreedTimeTemplates($this))->toContain(PrincipalWillReplyTemplate::NAME)
        ->and(agreedTimeTemplates($this))->not->toContain(OriginalStandsTemplate::NAME);
});

it('„tu středu zrušte“ po potvrzeném přesunu: nic se nezruší a Bára se dozví, že platí nový čas', function () {
    [$original, $moved, $card] = agreedTimeMovedInTurn($this);
    CardAnswers::answer($this->scene, $card, ['option' => 'confirm']);

    $result = agreedTimeTurn($this, 'Tu středu zrušte.', CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null]);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(sprintf(VisitOfTurn::MOVED, $original, $moved, '2026-11-12T09:00:00+01:00'))
        ->and($this->scene->load($moved)->state)->toBe(AppointmentState::Agreed);
});

it('řemeslník přesun nepotvrdí do lhůty: původní platí a zákazník dostane tutéž šablonu s jeho časem', function () {
    [$original, $moved] = agreedTimeMovedInTurn($this);

    Outbound::at('2026-11-10 12:01');
    Appointments::timers();
    Turns::drainEvents();

    expect([$this->scene->load($moved)->state, $this->scene->load($moved)->end_reason])->toBe([AppointmentState::Released, EndReason::Expired])
        ->and($this->scene->load($original)->state)->toBe(AppointmentState::Agreed)
        ->and(agreedTimeBodies($this, OriginalStandsTemplate::NAME))->toBe([AGREED_STANDS])
        ->and(agreedTimeTemplates($this))->not->toContain(PrincipalWillReplyTemplate::NAME);
});

it('čas, který nejde (dnes, mimo lhůtu na potvrzení): nic se nezmění a původní platí', function () {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = agreedTimeTurn($this, 'Šlo by to dnes odpoledne?', ChangeAppointmentTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null, 'parts' => [['starts_at' => '2026-11-09T14:00:00+01:00', 'ends_at' => '2026-11-09T15:00:00+01:00']]]);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Čas se nezměnil:')
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1)
        ->and($this->scene->load($original)->state)->toBe(AppointmentState::Agreed);
});

it('termín ve stavu, který nástroj nemění, zůstane a Bára dostane jeho stav', function (string $tool, array $input, string $state) {
    $holder = $state === 'awaiting_tradesman' ? $this->scene->customer() : $this->scene->tradesman();
    $id = $this->scene->held($holder, Appointments::slot('2026-11-11 09:00'));
    $before = count(agreedTimeProposals($this->scene));

    $result = agreedTimeTurn($this, 'Tohle nepůjde.', $tool, $input);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(sprintf(VisitOfTurn::OTHER_STATE, $id, $state))
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1)
        ->and($this->scene->load($id)->state->value)->toBe($state)
        ->and(agreedTimeProposals($this->scene, $before))->toBe([]);
})->with([
    'zrušení žádosti zákazníka' => [CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null], 'awaiting_tradesman'],
    'zrušení nabídky řemeslníka' => [CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null], 'awaiting_customer'],
    'změna nabídky řemeslníka' => [ChangeAppointmentTimeTool::NAME, agreedTimeMove(), 'awaiting_customer'],
]);

it('cizí termín: zakázka jiného zákazníka v job_id odmítne brána, nic se nestane', function (string $tool, Closure $input) {
    $other = $this->scene->otherCustomer();
    $otherId = $other->agreed(Appointments::slot('2026-11-11 09:00'));
    BlindFake::knows($other->jobId, 'zakázka jiného zákazníka je záměrně podstrčená, test hlídá bránu');

    $result = agreedTimeTurn($this, 'Ruším to.', $tool, $input($other->jobId));

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:reject')
        ->and($result->text)->toBe(CustomerScopeStep::OTHER_CUSTOMER)
        ->and($other->load($otherId)->state)->toBe(AppointmentState::Agreed)
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1);
})->with([
    'zrušení' => [CancelAgreedTimeTool::NAME, fn (string $job) => ['starts_at' => AGREED_AT, 'job_id' => $job]],
    'přesun' => [ChangeAppointmentTimeTool::NAME, fn (string $job) => agreedTimeMove(jobId: $job)],
]);

it('cizí termín ve stejném čase bez job_id: nic se nestane a výsledek o něm nic neprozradí', function () {
    $own = $this->scene->agreed(Appointments::slot('2026-11-12 09:00'));
    $other = $this->scene->otherCustomer();
    $otherId = $other->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = agreedTimeTurn($this, 'Ruším to.', CancelAgreedTimeTool::NAME, ['starts_at' => AGREED_AT, 'job_id' => null]);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(VisitOfTurn::NOT_AGREED.' '.sprintf(VisitOfTurn::AGREED_TIMES, '2026-11-12T09:00:00+01:00'))
        ->and($result->text)->not->toContain($otherId)
        ->and($other->load($otherId)->state)->toBe(AppointmentState::Agreed)
        ->and($this->scene->load($own)->state)->toBe(AppointmentState::Agreed);
});

/** Bára v rozhovoru se zákazníkem `$scene`, pod stropem brány pro akci `$type`. */
function agreedTimeAssistant(Appointments $scene, string $type): Actor
{
    return GateCeiling::under($scene->assistant(), $type, $scene->customerId);
}

/** Zrušení nebo přesun domluveného termínu `$id` za zákazníka aktérem `$actor` přes `Actions::run`. */
function agreedTimeRun(Appointments $scene, Actor $actor, string $type, string $id): Result
{
    $action = $type === CancelForCustomer::class
        ? new CancelForCustomer($id, $scene->load($id)->version)
        : new RescheduleForCustomer($id, [Appointments::slot('2026-11-12 09:00')], $scene->load($id)->version);

    return app(Actions::class)->run($actor, $action, 'agreed:'.$id.':'.$actor->kind->value);
}

it('za zákazníka domluvený termín nezruší ani nepřesune nikdo, kdo nestojí na jeho straně', function (string $type, Closure $actor) {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = agreedTimeRun($this->scene, $actor($this->scene, $type), $type, $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, CancelForCustomer::NOT_AGREED])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(HoldTurns::appointments($this->scene))->toHaveCount(1);
})->with([
    'zrušení' => CancelForCustomer::class,
    'přesun' => RescheduleForCustomer::class,
])->with([
    'řemeslník' => [fn (Appointments $s) => $s->tradesman()],
    'Bára za řemeslníka' => [fn (Appointments $s) => $s->assistantFor()],
    'Bára bez stropu' => [fn (Appointments $s) => $s->assistant()],
    'Bára pod stropem bez rozsahu' => [fn (Appointments $s) => $s->assistant()->under(VerdictCeiling::explicit())],
    'systém' => [fn (Appointments $s) => $s->system()],
]);

it('Bára pod stropem zákazníka termín zruší i přesune jen ve stavu domluvený', function (string $type) {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $result = agreedTimeRun($this->scene, agreedTimeAssistant($this->scene, $type), $type, $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, CancelForCustomer::NOT_AGREED])
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
})->with(['zrušení' => CancelForCustomer::class, 'přesun' => RescheduleForCustomer::class]);

it('domluvený termín jiného zákazníka v rozhovoru se zákazníkem: mimo rozsah brány', function (string $type) {
    $other = $this->scene->otherCustomer();
    $id = $other->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = agreedTimeRun($other, agreedTimeAssistant($this->scene, $type), $type, $id);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'outside_ceiling_scope'])
        ->and($other->load($id)->state)->toBe(AppointmentState::Agreed);
})->with(['zrušení' => CancelForCustomer::class, 'přesun' => RescheduleForCustomer::class]);
