<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\ReceiptConfirmationOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Šablona z myšlení přes skutečné odchozí zprávy (#227 část 1/2, #36): zprávu parťák zahajuje sám, proto ji drží
 * strop zahájených zpráv a tiché hodiny jako každou jinou zahajovanou zprávu. Šev 3 s fake modelem nad podnětem
 * místnosti, odchozí zprávy jsou fronta s plánovačem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník dnes dostal 3 zahájené zprávy, myšlení pošle šablonu | zpráva se stáhne (`initiated_limit`), řemeslník dostane otázku |
 * | myšlení pošle šablonu ve 20:00 | zpráva čeká ve frontě na okno firmy |
 * | stejná šablona témuž zákazníkovi podruhé téhož dne | odmítnuto (`SAME_TODAY`) |
 * | druhý den znovu potvrzení přijetí téže zprávy | odmítnuto (`NOTHING_TO_CONFIRM`), zákazník má jedno potvrzení |
 *
 * „Teď“ je pondělí 9. 11. 2026, okno firmy je otevřené od rána.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    // Člen přidaný po startu konzumentů pošle joby na rod účtu a pády jména; předmětem tu nejsou.
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myslící tah nad místností `$room`, který zákazníkovi potvrdí přijetí zprávy a pak odpoví `$after`; vrátí model tahu. */
function receiptThought(Company $company, string $room, Reply ...$after): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReceiptConfirmationTemplate::NAME, 'claims' => []], id: 'call_receipt'), ...$after]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

function receiptMessage(Company $company, string $room): RoomMessage
{
    $receipts = array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->template === ReceiptConfirmationTemplate::NAME));
    expect($receipts)->toHaveCount(1);

    return $receipts[0];
}

/** @return list<AssistantDecision> */
function receiptDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => AssistantDecision::query()->get()->all());
}

it('čtvrtá zahájená zpráva dne: šablona z myšlení se stáhne a řemeslník dostane otázku ke stropu', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-09 10:00');
    $customer = Outbound::customer($company, 'sms');
    foreach (range(1, 3) as $ignored) {
        Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }

    receiptThought($company, $customer['room']);
    $queued = receiptMessage($company, $customer['room']);
    Outbound::dispatch('2026-11-09 10:05');
    app(EventConsumers::class)->run();
    $limit = array_values(array_filter(Outbound::proposals($company), fn ($proposal) => ($proposal->payload['kind'] ?? null) === 'initiated_limit'));

    expect($queued->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and(Outbound::message($company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('initiated_limit')
        ->and($limit)->toHaveCount(1)
        ->and($limit[0]->payload['withdrawal']['message_id'])->toBe($queued->id)
        ->and(receiptDecisions($company)[0]->kind)->toBe(DecisionKind::Acted);
});

it('šablona z myšlení ve 20:00: zpráva čeká ve frontě na okno firmy', function () {
    $company = Companies::create('Hájek podlahy');
    $evening = Outbound::at('2026-11-09 20:00');
    $customer = Outbound::customer($company, 'sms');

    receiptThought($company, $customer['room']);
    $queued = receiptMessage($company, $customer['room']);

    expect($queued->status)->toBe(OutboundStatus::Queued)
        ->and($queued->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and($queued->held_until?->greaterThan($evening))->toBeTrue()
        ->and(receiptDecisions($company)[0]->kind)->toBe(DecisionKind::Acted);
});

it('stejná šablona podruhé téhož dne neodejde; druhý den potvrzení téže zprávy taky ne', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-09 10:00');
    $customer = Outbound::customer($company, 'sms');

    receiptThought($company, $customer['room']);
    Outbound::dispatch('2026-11-09 10:05');
    $again = receiptThought($company, $customer['room'], ReplyTurns::silent());
    Outbound::at('2026-11-10 10:00');
    $nextDay = receiptThought($company, $customer['room'], ReplyTurns::silent());

    expect(ReplyTurns::results($again)[0][0])->toStartWith(sprintf(SendCustomerTemplateTool::SAME_TODAY, ReceiptConfirmationTemplate::NAME))
        ->and(ReplyTurns::results($nextDay)[0][0])->toStartWith(ReceiptConfirmationOffer::NOTHING_TO_CONFIRM)
        ->and(receiptMessage($company, $customer['room'])->initiated_by)->toBe(InitiatedBy::Assistant);
});
