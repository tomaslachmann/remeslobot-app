<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\ToolOutcome;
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
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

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
 * Další tah: zákazník napíše `$text` a Bára zavolá `withdraw_held_time` se začátkem `$startsAt`, pak mu odpoví.
 * Vrátí výstup volání.
 */
function heldTimeWithdrawnInTurn(mixed $test, mixed $startsAt = HELD_AT, string $text = 'Tak už nic, nakonec to nepotřebuju.'): ToolOutcome
{
    Rooms::sms($test->scene->company, HELD_PHONE, $text);
    RecordingDecision::forget();
    FakeModel::swap([
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => $startsAt], id: 'call_withdraw'),
        ReplyTurns::call('Dobře, termín vám už nedržím.', id: 'call_reply_withdrawn'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($test->scene->company, $test->room);
    HoldTurns::consumers();

    return RecordingDecision::output('call_withdraw');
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

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:'.($granted ? 'execute_and_notify' : 'execute'))
        ->not->toContain('gate_decision:propose')
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(WithdrawHeldTimeTool::WITHDRAWN)
        ->and(HoldTurns::facts($result))->toBe(['appointment_id' => $id, 'state' => 'released'])
        ->and($result->reachedTradesman)->toBe(WithdrawHeldTimeTool::REACHED)
        ->and([$this->scene->load($id)->state, $this->scene->load($id)->end_reason])->toBe([AppointmentState::Released, EndReason::Withdrawn])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->find($card->id)->status))->toBe(ProposalStatus::Withdrawn)
        ->and(heldTimeShapes($new))->toBe([['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.']])
        ->and($new[0]->subject_id)->toBe($id)
        ->and($result->proposalId)->toBe($new[0]->id)
        ->and(Turns::handoffs($this->scene->company))->toBe([])
        ->and(array_slice(array_column(Turns::outbound($this->scene->company, $this->room), 'body'), -1))->toBe(['Dobře, termín vám už nedržím.']);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('poptávka bez termínu dostane na konci tahu jednu novou kartu poptávky a vedle ní jen větu o termínu, nic nezdvojí', function () {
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

    // Karta termínu kartu poptávky zastoupila (#1198); když termín zanikne, poptávka je dál otevřená a kartu zase má.
    // Věta je o termínu (subjekt termín, bez zakázky), karta o poptávce: jedna každá, žádná otázka ani předání.
    expect($this->scene->load($id)->end_reason)->toBe(EndReason::Withdrawn)
        ->and(array_map(fn (Proposal $p) => [$p->idempotency_key, $p->status], $cards))
        ->toBe([[TurnEnquiryCards::key($job->id), ProposalStatus::Withdrawn], [TurnEnquiryCards::key($job->id, 1), ProposalStatus::Pending]])
        ->and(heldTimeShapes($new))->toEqualCanonicalizing([
            ['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.'],
            ['notice', 'room', TurnEnquiryCards::heading('Oprava podlahy')],
        ])
        ->and(collect($new)->firstWhere('subject_type', 'appointment')->payload)->not->toHaveKey('job_id')
        ->and(Turns::handoffs($scene->company))->toBe([]);
});

it('domluvený termín Bára nezruší: dozví se to, nic se neuvolní a řemeslník nic nedostane', function () {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    $before = heldTimeProposals($this->scene);

    $result = heldTimeWithdrawnInTurn($this);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(sprintf(WithdrawHeldTimeTool::AGREED, $id))
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(array_slice(heldTimeProposals($this->scene), count($before)))->toBe([]);
});

it('čas, ve kterém žádná žádost zákazníka nečeká: nic se neuvolní a Bára dostane začátky jeho čekajících termínů', function () {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    $other = $this->scene->otherCustomer();
    $otherId = $other->held($other->customer(), Appointments::slot('2026-11-12 09:00'));

    $result = heldTimeWithdrawnInTurn($this, '2026-11-12T09:00:00+01:00');

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe(WithdrawHeldTimeTool::NOT_HELD.' '.sprintf(WithdrawHeldTimeTool::HELD_TIMES, HELD_AT))
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($other->load($otherId)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('zákazník bez čekajícího termínu: nic se neuvolní a Bára se dozví, že nic nečeká', function (mixed $startsAt, string $text) {
    $result = heldTimeWithdrawnInTurn($this, $startsAt);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe($text);
})->with([
    'žádný termín' => [HELD_AT, WithdrawHeldTimeTool::NOT_HELD],
    'čas bez posunu' => ['2026-11-11 09:00', WithdrawHeldTimeTool::INVALID_TIME],
]);

it('druhé volání v témž tahu nic dalšího neuvolní a řemeslník druhou větu nedostane', function () {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    $before = heldTimeProposals($this->scene);
    Rooms::sms($this->scene->company, HELD_PHONE, 'Tak už nic.');
    FakeModel::swap([
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT], id: 'call_withdraw'),
        Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT], id: 'call_again'),
        ReplyTurns::call('Dobře, termín vám už nedržím.', id: 'call_reply_again'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();

    expect(RecordingDecision::output('call_again')->isError)->toBeTrue()
        ->and(RecordingDecision::output('call_again')->text)->toBe(WithdrawHeldTimeTool::NOT_HELD)
        ->and($this->scene->load($id)->end_reason)->toBe(EndReason::Withdrawn)
        ->and(heldTimeShapes(array_slice(heldTimeProposals($this->scene), count($before))))->toBe([['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.']]);
});

it('obnovený tah po pádu před větou řemeslníkovi: termín zůstane uvolněný a věta vznikne jednou', function () {
    $id = heldTimeHeldInTurn($this->scene, $this->scene->jobId);
    $before = heldTimeProposals($this->scene);
    Rooms::sms($this->scene->company, HELD_PHONE, 'Tak už nic.');
    FakeModel::swap([Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => HELD_AT], id: 'call_withdraw'), ReplyTurns::call('Dobře, termín vám už nedržím.', id: 'call_reply_resumed'), ReplyTurns::checkPasses()]);
    Turns::breakInserts('proposals');

    expect(fn () => Turns::run($this->scene->company, $this->room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    RecordingDecision::forget();
    Turns::run($this->scene->company, $this->room);
    HoldTurns::consumers();

    expect(RecordingDecision::output('call_withdraw')->text)->toStartWith(WithdrawHeldTimeTool::WITHDRAWN)
        ->and($this->scene->load($id)->end_reason)->toBe(EndReason::Withdrawn)
        ->and(heldTimeShapes(array_slice(heldTimeProposals($this->scene), count($before))))->toBe([['notice', 'appointment', 'Zákazník svou žádost o termín stáhl.']]);
});
