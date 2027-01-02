<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawHeldTimeTexts;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawHeldTimeTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Zákazník odvolá podržený termín (#1210, zakladatel 18. 11. 2026: „Bára uvolní a řekne to (Recommended)“: „Termín sama
 * uvolní, kartu stáhne a řemeslníkovi to řekne jednou větou. Je to přání zákazníka o jeho vlastním termínu, nic
 * neslibuje.“). Že zákazník odvolal, posoudí model, tady fake (`withdraw_held_time`). Přes šev: tah zákazníka s fake
 * modelem, konzumenti událostí. „Teď“ je pondělí 9. 11. 2026 10:00, podržený čas středa 11. 11. 2026 9:00.
 */
uses(CleanDatabase::class);

const HELD_AT = '2026-11-11T09:00:00+01:00';

const HELD_PHONE = '777123456';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene(phone: HELD_PHONE);
    $this->room = HoldTurns::room($this->scene);
    GrantedAreas::install(false);
});

afterEach(fn () => HoldTurns::repair());

/** Tah, ve kterém Bára zákazníkovi podrží středu 9:00 k zakázce `$jobId`: termín čeká na řemeslníka a ten má kartu termínu. */
function heldTimeHeldInTurn(Appointments $scene, ?string $jobId): string
{
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $jobId));
    HoldTurns::consumers();
    [$appointment] = HoldTurns::appointments($scene);
    expect($appointment->state)->toBe(AppointmentState::AwaitingTradesman);

    return $appointment->id;
}

/**
 * Další tah: zákazník napíše `$text` a Bára zavolá `withdraw_held_time` se začátkem `$startsAt` (a `$jobId`), pak mu
 * odpoví. Vrátí výstup volání.
 */
function heldTimeWithdrawnInTurn(mixed $test, mixed $startsAt = HELD_AT, string $text = 'Tak už nic, nakonec to nepotřebuju.', mixed $jobId = null): ToolOutcome
{
    Rooms::sms($test->scene->company, HELD_PHONE, $text);
    RecordingDecision::forget();
    FakeModel::swap([
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => $startsAt, 'job_id' => $jobId], id: 'call_withdraw'),
        ReplyTurns::call('Dobře, termín vám už nedržím.', id: 'call_reply_withdrawn'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($test->scene->company, $test->room);
    HoldTurns::consumers();

    return RecordingDecision::output('call_withdraw');
}

/** Další otevřená zakázka zákazníka scény `$scene` (od téhož řemeslníka). */
function heldTimeSecondJob(Appointments $scene, string $title = 'Kuchyň'): Appointments
{
    return new Appointments($scene->company, $scene->workerId, $scene->customerId, Jobs::create($scene->company, $scene->customerId, $title));
}

/** @return list<Proposal> návrhy firmy od nejstaršího */
function heldTimeProposals(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(Proposal::query()->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** @return list<array{string, string, mixed}> návrhy `$proposals` jako druh, subjekt a text (u otázky druh obsahu) */
function heldTimeShapes(array $proposals): array
{
    return array_map(fn (Proposal $p) => [$p->type, $p->subject_type, $p->payload['text'] ?? $p->payload['kind'] ?? null], $proposals);
}

it('na odvolání Bára podržený termín uvolní, karta termínu se stáhne a řemeslník dostane jednu větu, nic dalšího', function (bool $granted) {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    $before = heldTimeProposals($this->scene);
    [$card] = array_values(array_filter($before, fn (Proposal $p) => ($p->payload['kind'] ?? null) === 'appointment_request'));
    GrantedAreas::install($granted, onlyFor: $this->scene->customerId);

    $result = heldTimeWithdrawnInTurn($this);
    $new = array_slice(heldTimeProposals($this->scene), count($before));

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute')
        ->not->toContain('gate_decision:propose')
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(TurnNotice::saying(WithdrawHeldTimeTexts::WITHDRAWN, true, WithdrawHeldTimeTexts::TOLD))
        ->and(HoldTurns::facts($result))->toBe(['appointment_id' => $id, 'state' => 'released', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]])
        ->and($result->reachedTradesman)->toBe(WithdrawHeldTimeTool::REACHED)
        ->and([$this->scene->load($id)->state, $this->scene->load($id)->end_reason])->toBe([AppointmentState::Released, EndReason::Withdrawn])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->find($card->id)->status))->toBe(ProposalStatus::Withdrawn)
        ->and(heldTimeShapes($new))->toBe([['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.']])
        ->and($new[0]->subject_id)->toBe($id)
        ->and($result->proposalId)->toBe($new[0]->id)
        ->and(Turns::handoffs($this->scene->company))->toBe([])
        ->and(array_slice(array_column(Turns::outbound($this->scene->company, $this->room), 'body'), -1))->toBe(['Dobře, termín vám už nedržím.'])
        // Kontrola odpovědi ví, který čas se uvolnil (review #1266, L2).
        ->and(array_values(array_filter(ReplyTurns::checkedClaims(ReplyTurns::checkCalls(app(FakeModel::class))[0]), fn (array $claim) => $claim['kind'] === ClaimCheck::REACHED_TRADESMAN)))
        ->toBe([['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => WithdrawHeldTimeTool::REACHED, 'parts' => [['starts_at' => HELD_AT, 'ends_at' => '2026-11-11T10:00:00+01:00']]]]]);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('„o termínech mi nedávej vědět“: termín je uvolněný a Bára se nedozví, že řemeslník dostal zprávu', function () {
    heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    Rules::id(Rules::agree($this->scene->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'log', 'about' => 'appointments']));

    $text = heldTimeWithdrawnInTurn($this)->text;

    expect($text)->toStartWith('Termín je uvolněný, karta termínu se řemeslníkovi stáhne. Napiš')->toContain(TurnNotice::UNTOLD)->not->toContain('a řemeslník dostal zprávu');
});

it('poptávka bez termínu: tah se staženým termínem jí kartu poptávky nezaloží, řemeslník dostane jen větu o termínu', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    FakeModel::swap([
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Oprava podlahy', 'separate_job' => false], id: 'call_enquiry'),
        ReplyTurns::call('Kdy by se vám hodilo zaměření?'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($scene->company, $this->room);
    [$job] = HoldTurns::enquiries($scene);
    Rooms::sms($scene->company, HELD_PHONE, 'Hodila by se mi středa v devět.');
    $id = heldTimeHeldInTurn($scene, $job->id);
    $before = heldTimeProposals($scene);

    heldTimeWithdrawnInTurn($this);
    $new = array_slice(heldTimeProposals($scene), count($before));
    $cards = array_values(array_filter(heldTimeProposals($scene), fn (Proposal $p) => str_starts_with($p->idempotency_key, 'enquiry-card:')));

    // Karta termínu kartu poptávky zastoupila (#1198). Rozhodnutí orchestrátora 21. 11. 2026 k review #1266, S2:
    // „Tah, ve kterém Bára stáhla podržený termín, nezaloží pro tutéž zakázku novou kartu poptávky. Řemeslník dostane
    // jen jednu větu.“ Co s poptávkou dál, řeší myšlení v dalších tazích.
    expect($this->scene->load($id)->end_reason)->toBe(EndReason::Withdrawn)
        ->and(array_map(fn (Proposal $p) => [$p->idempotency_key, $p->status], $cards))->toBe([[TurnEnquiryCards::key($job->id), ProposalStatus::Withdrawn]])
        ->and(heldTimeShapes($new))->toBe([['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.']])
        ->and($new[0]->payload)->not->toHaveKey('job_id')
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('domluvený termín Bára nezruší: dozví se to, nic se neuvolní a řemeslník nic nedostane', function () {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    $before = heldTimeProposals($this->scene);

    $result = heldTimeWithdrawnInTurn($this);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(sprintf(WithdrawHeldTimeTexts::AGREED, $id))
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(array_slice(heldTimeProposals($this->scene), count($before)))->toBe([]);
});

it('čas, ve kterém žádná žádost zákazníka nečeká: nic se neuvolní a Bára dostane začátky jeho čekajících termínů', function () {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    $other = $this->scene->otherCustomer();
    $otherId = $other->held($other->customer(), Appointments::slot('2026-11-12 09:00'));

    $result = heldTimeWithdrawnInTurn($this, '2026-11-12T09:00:00+01:00');

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(WithdrawHeldTimeTexts::NOT_HELD.' '.sprintf(WithdrawHeldTimeTexts::HELD_TIMES, HELD_AT))
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($other->load($otherId)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('zákazník bez čekajícího termínu: nic se neuvolní a Bára se dozví, že nic nečeká', function (mixed $startsAt, string $text) {
    $result = heldTimeWithdrawnInTurn($this, $startsAt);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe($text);
})->with([
    'žádný termín' => [HELD_AT, WithdrawHeldTimeTexts::NOT_HELD],
    'čas bez posunu' => ['2026-11-11 09:00', WithdrawHeldTimeTexts::INVALID_TIME],
]);

it('druhé volání v témž tahu nic dalšího neuvolní a řemeslník druhou větu nedostane', function () {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    $before = heldTimeProposals($this->scene);
    Rooms::sms($this->scene->company, HELD_PHONE, 'Tak už nic.');
    FakeModel::swap([
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT, 'job_id' => null], id: 'call_withdraw'),
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT, 'job_id' => null], id: 'call_again'),
        ReplyTurns::call('Dobře, termín vám už nedržím.', id: 'call_reply_again'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();

    expect(RecordingDecision::output('call_again')->isError)->toBeTrue()
        ->and(RecordingDecision::output('call_again')->text)->toBe(sprintf(WithdrawHeldTimeTexts::WITHDRAWN_IN_TURN, $id))
        ->and($this->scene->load($id)->end_reason)->toBe(EndReason::Withdrawn)
        ->and(heldTimeShapes(array_slice(heldTimeProposals($this->scene), count($before))))->toBe([['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.']]);
});

it('obnovený tah po pádu před větou řemeslníkovi: termín zůstane uvolněný a věta vznikne jednou', function () {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    $before = heldTimeProposals($this->scene);
    Rooms::sms($this->scene->company, HELD_PHONE, 'Tak už nic.');
    FakeModel::swap([Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT, 'job_id' => null], id: 'call_withdraw'), ReplyTurns::call('Dobře, termín vám už nedržím.', id: 'call_reply_resumed'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('proposals');

    expect(fn () => Turns::run($this->scene->company, $this->room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    RecordingDecision::forget();
    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();

    expect(RecordingDecision::output('call_withdraw')->text)->toStartWith(TurnNotice::saying(WithdrawHeldTimeTexts::WITHDRAWN, true, WithdrawHeldTimeTexts::TOLD))
        ->and($this->scene->load($id)->end_reason)->toBe(EndReason::Withdrawn)
        ->and(heldTimeShapes(array_slice(heldTimeProposals($this->scene), count($before))))->toBe([['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.']]);
});

it('nabídka řemeslníka čekající na zákazníka: nic se neuvolní a Bára ji má předat řemeslníkovi', function () {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $result = heldTimeWithdrawnInTurn($this);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(sprintf(WithdrawHeldTimeTexts::OFFERED, $id))
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('stažený přesun: uvolní se jen přesun a Bára se dozví, že původní domluvený termín platí dál', function () {
    $original = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($this->scene->propose($this->scene->customer(), $original, Appointments::slot('2026-11-12 09:00'))));

    $result = heldTimeWithdrawnInTurn($this, '2026-11-12T09:00:00+01:00');

    expect($result->text)->toStartWith(TurnNotice::saying(WithdrawHeldTimeTexts::WITHDRAWN.' '.WithdrawHeldTimeTexts::ORIGINAL_STAYS, true, WithdrawHeldTimeTexts::TOLD))
        ->and(HoldTurns::facts($result))->toBe([
            'appointment_id' => $moved, 'state' => 'released', 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']],
            'original_appointment' => ['id' => $original, 'state' => 'agreed', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]],
        ])
        ->and($this->scene->load($moved)->end_reason)->toBe(EndReason::Withdrawn)
        ->and($this->scene->load($original)->state)->toBe(AppointmentState::Agreed);
});

it('stejný okamžik zapsaný s jiným posunem termín najde a stáhne', function () {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);

    $result = heldTimeWithdrawnInTurn($this, '2026-11-11T08:00:00+00:00');

    expect($result->text)->toStartWith(TurnNotice::saying(WithdrawHeldTimeTexts::WITHDRAWN, true, WithdrawHeldTimeTexts::TOLD))
        ->and($this->scene->load($id)->end_reason)->toBe(EndReason::Withdrawn);
});

it('začátky čekajících termínů dostane Bára od nejdřívějšího, ne v pořadí podržení', function () {
    heldTimeSecondJob($this->scene)->held($this->scene->customer(), Appointments::slot('2026-11-12 09:00'));
    $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = heldTimeWithdrawnInTurn($this, '2026-11-13T09:00:00+01:00');

    expect($result->text)->toBe(WithdrawHeldTimeTexts::NOT_HELD.' '.sprintf(WithdrawHeldTimeTexts::HELD_TIMES, HELD_AT.', 2026-11-12T09:00:00+01:00'));
});

it('dva čekající termíny v tom čase u dvou zakázek: bez job_id nic nevybere a dostane zakázky, s job_id stáhne jen ten jeden', function () {
    $second = heldTimeSecondJob($this->scene);
    $first = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $other = $second->held($second->customer(), Appointments::slot('2026-11-11 09:00'));
    $jobs = json_encode([['job_id' => $this->scene->jobId, 'title' => 'Koupelna Nováková'], ['job_id' => $second->jobId, 'title' => 'Kuchyň']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $unchosen = heldTimeWithdrawnInTurn($this);
    $chosen = heldTimeWithdrawnInTurn($this, jobId: strtoupper($second->jobId));

    // Rozhodnutí orchestrátora 21. 11. 2026 k review #1266, S1: „Termín se vybere volitelným `job_id`, ověřeným přes
    // `CustomerJobs::openId`. Když ani tak nejde jednoznačně vybrat, model dostane pokyn předat věc přes `ask_tradesman`.“
    expect($unchosen->isError)->toBeTrue()
        ->and($unchosen->text)->toBe(sprintf(WithdrawHeldTimeTexts::AMBIGUOUS, $jobs))
        ->and($chosen->text)->toStartWith(TurnNotice::saying(WithdrawHeldTimeTexts::WITHDRAWN, true, WithdrawHeldTimeTexts::TOLD))
        ->and($this->scene->load($first)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($this->scene->load($other)->end_reason)->toBe(EndReason::Withdrawn);
});

it('dva čekající termíny v tom čase u téže zakázky: nic se neuvolní a Bára to má předat řemeslníkovi', function (bool $withJob) {
    $first = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $second = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));

    $result = heldTimeWithdrawnInTurn($this, jobId: $withJob ? $this->scene->jobId : null);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(WithdrawHeldTimeTexts::UNCLEAR)
        ->and([$this->scene->load($first)->state, $this->scene->load($second)->state])->toBe([AppointmentState::AwaitingTradesman, AppointmentState::AwaitingTradesman]);
})->with(['bez job_id' => false, 's job_id' => true]);

it('job_id, který není otevřenou zakázkou zákazníka, nic neuvolní', function () {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    $foreign = $this->scene->otherCustomer();
    BlindFake::knows($foreign->jobId, 'test chyby: zakázka jiného zákazníka mezi otevřenými zakázkami v promptu není; fake ji posílá schválně');

    $result = heldTimeWithdrawnInTurn($this, jobId: $foreign->jobId);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(WithdrawHeldTimeTexts::NOT_OPEN_JOB)
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('platné job_id jiné zakázky, než u které termín čeká: nic se neuvolní a Bára dostane zakázku, u které čeká', function () {
    $second = heldTimeSecondJob($this->scene);
    $id = $second->held($second->customer(), Appointments::slot('2026-11-11 09:00'));
    $jobs = json_encode([['job_id' => $second->jobId, 'title' => 'Kuchyň']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $result = heldTimeWithdrawnInTurn($this, jobId: $this->scene->jobId);

    // Review #1266 kolo 2, S1: ne „nic nečeká“ s pokynem volat znovu se stejným začátkem.
    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(sprintf(WithdrawHeldTimeTexts::OTHER_JOB, $jobs))
        ->and($second->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('po stažení jednoho termínu dostane volání s jiným začátkem v témž tahu pravdu o čekajících, ne „už uvolněno“', function () {
    $wednesday = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $second = heldTimeSecondJob($this->scene);
    $thursday = $second->held($second->customer(), Appointments::slot('2026-11-12 09:00'));
    Rooms::sms($this->scene->company, HELD_PHONE, 'Středu už nechci.');
    RecordingDecision::forget();
    FakeModel::swap([
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT, 'job_id' => null], id: 'call_withdraw'),
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => '2026-11-13T09:00:00+01:00', 'job_id' => null], id: 'call_friday'),
        ReplyTurns::call('Dobře, středu vám už nedržím.', id: 'call_reply_friday'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);

    expect(RecordingDecision::output('call_friday')->text)->toBe(WithdrawHeldTimeTexts::NOT_HELD.' '.sprintf(WithdrawHeldTimeTexts::HELD_TIMES, '2026-11-12T09:00:00+01:00'))
        ->and($this->scene->load($wednesday)->end_reason)->toBe(EndReason::Withdrawn)
        ->and($second->load($thursday)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('jiná poptávka bez karty v tahu stažení kartu dostane: výjimka platí jen pro zakázku staženého termínu', function () {
    $scene = HoldTurns::withoutOpenJob($this->scene);
    FakeModel::swap([
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Oprava podlahy', 'separate_job' => false], id: 'call_enquiry'),
        ReplyTurns::call('Kdy by se vám hodilo zaměření?'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($scene->company, $this->room);
    [$floor] = HoldTurns::enquiries($scene);
    Rooms::sms($scene->company, HELD_PHONE, 'Hodila by se mi středa v devět.');
    heldTimeHeldInTurn($scene, $floor->id);
    $before = heldTimeProposals($scene);
    Rooms::sms($scene->company, HELD_PHONE, 'Podlahu nakonec ne, ale potřebuju vyměnit dveře.');
    FakeModel::swap([
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT, 'job_id' => null], id: 'call_withdraw'),
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Výměna dveří', 'separate_job' => true], id: 'call_doors'),
        ReplyTurns::call('Dobře, termín vám už nedržím a dveře jsem předala.', id: 'call_reply_doors'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $this->room);
    HoldTurns::consumers();
    $doors = array_values(array_filter(HoldTurns::enquiries($scene), fn ($job) => $job->id !== $floor->id))[0];
    $cards = array_values(array_filter(heldTimeProposals($scene), fn (Proposal $p) => str_starts_with($p->idempotency_key, 'enquiry-card:')));

    expect(array_map(fn (Proposal $p) => [$p->idempotency_key, $p->status], $cards))
        ->toEqualCanonicalizing([[TurnEnquiryCards::key($floor->id), ProposalStatus::Withdrawn], [TurnEnquiryCards::key($doors->id), ProposalStatus::Pending]])
        ->and(heldTimeShapes(array_slice(heldTimeProposals($scene), count($before))))->toEqualCanonicalizing([
            ['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.'],
            ['notice', 'room', TurnEnquiryCards::heading('Výměna dveří')],
        ]);
});

it('dvě stažení v jednom tahu: kontrola odpovědi dostane čas posledního staženého termínu', function () {
    $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $second = heldTimeSecondJob($this->scene);
    $second->held($second->customer(), Appointments::slot('2026-11-12 09:00'));
    Rooms::sms($this->scene->company, HELD_PHONE, 'Nakonec nechci ani jeden termín.');
    $model = FakeModel::swap([
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT, 'job_id' => null], id: 'call_withdraw'),
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => '2026-11-12T09:00:00+01:00', 'job_id' => null], id: 'call_withdraw_thursday'),
        ReplyTurns::call('Dobře, čtvrtek vám už nedržím.', id: 'call_reply_both'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);

    expect(array_values(array_filter(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]), fn (array $claim) => $claim['kind'] === ClaimCheck::REACHED_TRADESMAN)))
        ->toBe([['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => WithdrawHeldTimeTool::REACHED, 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']]]]]);
});
