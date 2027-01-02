<?php

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Assistant\Subjects\Job\JobTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Company\Company;
use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Events\JobContactAdded;
use App\Domain\Jobs\Events\JobCreated;
use App\Domain\Jobs\Events\JobStatusChanged;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Events\QuoteWithdrawn;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\Events\MessageScreened;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Rooms;

/*
 * Kdo je podnět, říká typ události (`Cueing`): jádro se podle druhu nevětví. Tady přímo proti typům,
 * včetně stavů, na které se v testu přes konzumenta nedá snadno dojít.
 */

uses(CleanDatabase::class);

// Řemeslníkem stažený návrh je schválení odloženého `test_command`, který je jen v testovacích modulech.
beforeEach(fn () => Proposals::registerTestModules());

/**
 * @param  array<string, mixed>  $payload
 */
function cueOf(Company $company, Cueing $type, array $payload, ?string $aggregateId = null): ?CueSubject
{
    $event = new StoredEvent(
        (string) Str::uuid7(), $company->id, 1, $type->name(), 1, $type->aggregate(), $aggregateId ?? (string) Str::uuid7(), 'system', null,
        (string) Str::uuid7(), CarbonImmutable::now(), LocalDate::fromString('2026-11-09'), $payload,
    );

    return CompanyContext::run($company->id, fn () => $type->cueSubject($event));
}

it('stav zprávy budí jen, když zpráva nedošla nebo se to neví', function (OutboundStatus $status, bool $cues) {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, '+420777123456')->roomId;
    $subject = cueOf($a, new MessageStatusChanged, ['room_id' => $room, 'status' => $status->value]);

    expect($subject?->id)->toBe($cues ? $room : null);
})->with([
    'unknown' => [OutboundStatus::Unknown, true],
    'failed' => [OutboundStatus::Failed, true],
    'withdrawn' => [OutboundStatus::Withdrawn, true],
    'undone' => [OutboundStatus::Undone, true],
    'queued' => [OutboundStatus::Queued, false],
    'dispatching' => [OutboundStatus::Dispatching, false],
    'sent' => [OutboundStatus::Sent, false],
    'delivered' => [OutboundStatus::Delivered, false],
    'read' => [OutboundStatus::Read, false],
]);

it('stav zprávy v místnosti přiřazené člověku míří do jeho místnosti', function () {
    $a = Companies::create('Hájek podlahy');
    $target = (string) Rooms::sms($a, '+420777123456')->roomId;
    $origin = (string) Str::uuid7();
    CompanyActions::run($a, new InsertRow('rooms', ['id' => $origin, 'company_id' => $a->id, 'person_id' => null, 'assigned_room_id' => $target]));

    expect(cueOf($a, new MessageStatusChanged, ['room_id' => $origin, 'status' => 'failed'])?->id)->toBe($target);
});

it('zpráva z místnosti bez člověka (skryté číslo) podnět nezaloží', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;

    expect(cueOf($a, app(MessageReceived::class), ['room_id' => $room, 'channel' => 'phone']))->toBeNull();
});

it('smazaná místnost ani cizí ID konzumenta nezastaví: podnět prostě není', function () {
    [$a, $b] = Companies::two();
    $roomOfB = (string) Rooms::sms($b, '+420777123456')->roomId;

    expect(cueOf($a, app(MessageScreened::class), ['room_id' => $roomOfB, 'channel' => 'sms']))->toBeNull()
        ->and(cueOf($a, new MessageStatusChanged, ['room_id' => $roomOfB, 'status' => 'failed']))->toBeNull();
});

it('termín u zákazníka bez místnosti míří na zakázku, zakázka jiné firmy podnět nezaloží', function () {
    [$a, $b] = Companies::two();
    $withoutRoom = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $ofOtherCompany = Jobs::create($b, People::create($b, 'Eva Malá', '777123457'));
    $subject = cueOf($a, new AppointmentRequested, ['job_id' => $withoutRoom]);

    expect([$subject?->type, $subject?->id])->toBe(['job', $withoutRoom])
        ->and(cueOf($a, new AppointmentRequested, ['job_id' => $ofOtherCompany]))->toBeNull();
});

it('zpráva kanálu s karanténou budí až po karanténě, zpráva bez karantény hned při příjmu (#1758)', function (string $channel, bool $onReceipt) {
    $a = Companies::create('Hájek podlahy');
    $sms = Rooms::sms($a, '+420777123456');
    Outbound::silent($a, (string) $sms->senderPersonId);
    $payload = ['room_id' => (string) $sms->roomId, 'channel' => $channel];

    expect(cueOf($a, app(MessageReceived::class), $payload)?->id)->toBe($onReceipt ? $sms->roomId : null)
        ->and(cueOf($a, app(MessageScreened::class), $payload)?->id)->toBe($sms->roomId);
})->with([
    'SMS' => ['sms', false],
    'e-mail' => ['email', false],
    'výloha' => ['storefront', true],
]);

it('druh subjektu podnětu je jméno subjektu tahu a CHECK zná všechny druhy', function () {
    expect(CueSubject::ROOM)->toBe(RoomTurnSubject::NAME)
        ->and(CueSubject::JOB)->toBe(JobTurnSubject::NAME)
        ->and(CheckConstraints::values('assistant_cues_subject_type_check'))->toBe(CueSubject::TYPES);
});

it('označené typy události jsou právě ty z #222, #500, #229, #199, #1594, #1518, #1533 a #1610', function () {
    $types = array_filter(app(EventTypes::class)->all(), fn ($type) => $type instanceof Cueing);

    expect(array_values(array_map(fn (Cueing $type) => $type->name(), $types)))
        ->toEqualCanonicalizing([
            'appointment.agreed', 'appointment.cancelled', 'appointment.ended', 'appointment.hold_expiring', 'appointment.hold_extended', 'appointment.released', 'appointment.requested', 'appointment.unconfirmed',
            'room.message_received', 'room.message_screened', 'room.message_status_changed', 'room.resend_blocked',
            'job.created', 'job.status_changed', 'job.contact_added', 'proposal.raised', 'proposal.settled',
            'person.identifier_complained',
            'document.issued', 'payment.recorded', 'payment.reversed',
            'quote.sent', 'quote.accepted', 'quote.declined', 'quote.withdrawn',
            'calendar.absence_recorded', 'calendar.entry_cancelled',
        ]);
});

it('událost nabídky míří na její zakázku, zakázka jiné firmy podnět nezaloží (#1533)', function (Cueing $type) {
    [$a, $b] = Companies::two();
    $job = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $ofOtherCompany = Jobs::create($b, People::create($b, 'Eva Malá', '777123457'));
    $subject = cueOf($a, $type, ['job_id' => $job, 'revision_id' => (string) Str::uuid7(), 'revision_no' => 1]);

    expect([$subject?->type, $subject?->id])->toBe(['job', $job])
        ->and(cueOf($a, $type, ['job_id' => $ofOtherCompany, 'revision_id' => (string) Str::uuid7(), 'revision_no' => 1]))->toBeNull();
})->with([
    'quote.sent' => [fn () => new QuoteSent],
    'quote.accepted' => [fn () => new QuoteAccepted],
    'quote.declined' => [fn () => new QuoteDeclined],
    'quote.withdrawn' => [fn () => new QuoteWithdrawn],
]);

// Tabulka testů #522: technické přechody podnět nemají. Kurzory konzumentů a dočtení rozhovoru
// událost v logu nezapisují, takže podnět nevzniká už tím, že žádný typ není.
it('job.contact_removed a soubory nejsou podnět (technické přechody)', function (string $name) {
    $type = app(EventTypes::class)->named($name);

    expect($type)->not->toBeNull()->and($type)->not->toBeInstanceOf(Cueing::class);
})->with(['job.contact_removed', 'file.stored', 'file.scanned', 'file.deleted', 'attachment.added', 'attachment.removed']);

it('změna zakázky míří na zakázku, zakázka jiné firmy podnět nezaloží', function (Cueing $type) {
    [$a, $b] = Companies::two();
    $job = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $ofOtherCompany = Jobs::create($b, People::create($b, 'Eva Malá', '777123457'));
    $subject = cueOf($a, $type, [], $job);

    expect([$subject?->type, $subject?->id])->toBe(['job', $job])
        ->and(cueOf($a, $type, [], $ofOtherCompany))->toBeNull();
})->with([
    'job.created' => [fn () => app(JobCreated::class)],
    'job.status_changed' => [fn () => new JobStatusChanged],
    'job.contact_added' => [fn () => new JobContactAdded],
]);

it('vyřízený návrh v místnosti budí jen, když nevyšel', function (SettlementOutcome $outcome, bool $cues) {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    $question = Proposals::question($a, $room);
    $subject = cueOf($a, new ProposalSettled, ['subject_id' => $room, 'outcome' => $outcome->value, 'step_id' => null], $question);

    expect([$subject?->type, $subject?->id])->toBe($cues ? ['room', $room] : [null, null]);
})->with([
    'declined' => [SettlementOutcome::Declined, true],
    'failed' => [SettlementOutcome::Failed, true],
    'approved' => [SettlementOutcome::Approved, false],
    'answered' => [SettlementOutcome::Answered, false],
]);

it('stažený návrh v místnosti budí jen, když ho stáhl člověk', function (Closure $withdraw, bool $cues) {
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    /** @var string $withdrawn ID návrhu z datasetu */
    $withdrawn = $withdraw($a, $room);
    $subject = cueOf($a, new ProposalSettled, ['subject_id' => $room, 'outcome' => 'withdrawn', 'step_id' => null], $withdrawn);

    expect([$subject?->type, $subject?->id])->toBe($cues ? ['room', $room] : [null, null]);
})->with([
    'řemeslník potvrdil zrušení' => [fn (Company $a, string $room) => Proposals::cancelledByTradesman($a, $room), true],
    'parťák nahradil otázku' => [fn (Company $a, string $room) => Proposals::supersededByAssistant($a, $room), false],
    'parťák stáhl otázku' => [function (Company $a, string $room) {
        $question = Proposals::question($a, $room);
        app(DomainProposals::class)->withdraw(Actor::assistant($a->id), $question, 'withdraw-1');

        return $question;
    }, false],
    'stažení v logu není' => [fn (Company $a, string $room) => Proposals::question($a, $room), false],
]);

it('zamítnutý návrh mimo místnost (rozhovor řemeslníka) podnět nezaloží', function () {
    $a = Companies::create('Hájek podlahy');
    $tradesman = Proposals::tradesman($a);
    $question = Proposals::id(Proposals::raise($a, 'question', ['kind' => 'text', 'text' => 'Kdy?', 'options' => ['zítra']], $tradesman, subjectType: 'conversation'));

    expect(cueOf($a, new ProposalSettled, ['subject_id' => $tradesman, 'outcome' => 'declined', 'step_id' => null], $question))->toBeNull();
});

/**
 * Předání nad místností pod klíčem tahu, jak ho založí záloha tahu (výchozí {@see TurnKey::handoff()})
 * nebo poslední pojistka; vrátí ID návrhu a ID tahu.
 *
 * @param  (Closure(string): string)|null  $key  klíč z ID tahu
 * @return array{string, string}
 */
function roomHandoff(Company $company, string $room, ?Closure $key = null): array
{
    $turnId = (string) Str::uuid7();
    $handoff = Proposals::send($company, new RaiseProposal(
        type: 'question',
        subjectType: 'room',
        subjectId: $room,
        payload: [
            'kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(),
            'pending_tools' => [], 'customer_notified' => true,
        ],
        idempotencyKey: ($key ?? TurnKey::handoff(...))($turnId),
        turnId: $turnId,
        agentVersion: 'test-1',
        about: About::card(),
    ));

    return [Proposals::id($handoff), $turnId];
}

it('předání nad místností budí jen po tahu customer', function (bool $customer, Closure $key) {
    FixedTurnOrigins::allow(null, $customer);
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    [$handoff, $turn] = roomHandoff($a, $room, $key);
    $subject = cueOf($a, new ProposalRaised, ['subject_id' => $room, 'requires_signature' => false, 'turn_id' => $turn], $handoff);

    expect([$subject?->type, $subject?->id])->toBe($customer ? ['room', $room] : [null, null]);
})->with(['tah customer' => [true], 'jiný režim nebo neznámý tah' => [false]])
    ->with(['předání' => [TurnKey::handoff(...)], 'poslední pojistka' => [TurnKey::lastResort(...)]]);

it('jiný návrh tahu customer a návrh bez tahu podnět nezaloží', function () {
    FixedTurnOrigins::allow(null, true);
    $a = Companies::create('Hájek podlahy');
    $room = Proposals::room($a);
    $question = Proposals::question($a, $room);
    [$handoff] = roomHandoff($a, $room);

    expect(cueOf($a, new ProposalRaised, ['subject_id' => $room, 'requires_signature' => false, 'turn_id' => (string) Str::uuid7()], $question))->toBeNull()
        ->and(cueOf($a, new ProposalRaised, ['subject_id' => $room, 'requires_signature' => false, 'turn_id' => null], $handoff))->toBeNull();
});
