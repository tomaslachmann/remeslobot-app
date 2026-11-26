<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\Issuing;

/*
 * Sdílené založení karty „Vystavit a poslat“ z konceptu faktury (#1160), které zavolají nástroje faktury z věty
 * (#1506) a úpravy větou (#1509). Šev je přímé volání modulu z tahu řemeslníka; pravidla karty testuje
 * `InvoiceCardTest`. Koncept: neplátce, 2 ks baterie po 1 400 Kč, bezhotovostně na výchozí účet firmy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | koncept s řádky | karta čeká v rozhovoru řemeslníka; model dostane částku z kódu a že zákazníkovi nic neodchází |
 * | koncept se změnil, karta znovu | stará karta stažená, čeká jen nová s novou částkou |
 * | obnovený tah | druhá karta nevznikne, model dostane tutéž částku |
 * | firma bez účtu | karta nevznikne, model dostane důvod `bank_account_required` |
 * | koncept cizí firmy | karta nevznikne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->draft = Issuing::draft($this->scene->company, [Issuing::freeRow()]);
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Volání v rozhovoru řemeslníka scény; `$step` odliší volání různých tahů. */
function invoiceCardsRun(Appointments $scene, int $step): ToolRun
{
    $turn = new AssistantTurn('01a20000-0000-7000-8000-00000000000'.$step, $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    return new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));
}

/** @return list<array{payable: int, status: string}> karty faktury firmy v pořadí vzniku */
function invoiceCardStates(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('payload->command->type', IssueInvoiceCommand::NAME)->orderBy('created_at')->get()
        ->map(fn (Proposal $card) => ['payable' => $card->payload['command']['input']['payable'], 'status' => $card->status->value])->all());
}

it('karta z konceptu čeká u řemeslníka a model dostane částku z kódu', function () {
    Issuing::bankAccount($this->scene->company);

    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft);

    expect([$outcome->text, $outcome->isError])->toBe([ProposeDecision::PENDING.' Faktura na kartě je na 2 800 Kč; tuhle částku řekni řemeslníkovi tak, jak je. Zákazníkovi zatím nic neodchází.', false])
        ->and(invoiceCardStates($this->scene))->toBe([['payable' => 280000, 'status' => 'pending']]);
});

it('po změně konceptu nová karta nahradí čekající kartu téhož konceptu', function () {
    Issuing::bankAccount($this->scene->company);
    $cards = app(InvoiceCards::class);
    $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft);
    Issuing::draft($this->scene->company, [Issuing::freeRow(150000)], $this->draft);

    $outcome = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), invoiceCardsRun($this->scene, 2), $this->draft);

    expect($outcome->text)->toBe(ProposeDecision::PENDING.' '.CommandCards::REPLACED.' Faktura na kartě je na 3 000 Kč; tuhle částku řekni řemeslníkovi tak, jak je. Zákazníkovi zatím nic neodchází.')
        ->and(invoiceCardStates($this->scene))->toBe([['payable' => 280000, 'status' => 'withdrawn'], ['payable' => 300000, 'status' => 'pending']]);
});

it('obnovený tah druhou kartu nezaloží a řekne tutéž částku', function () {
    Issuing::bankAccount($this->scene->company);
    $cards = app(InvoiceCards::class);
    $run = invoiceCardsRun($this->scene, 1);
    $call = new ToolCall('call_a', 'propose_test', '{}');

    $first = $cards->raise($call, $run, $this->draft);
    $again = $cards->raise($call, $run, $this->draft);

    expect([$again->text, $again->proposalId])->toBe([$first->text, $first->proposalId])
        ->and(invoiceCardStates($this->scene))->toBe([['payable' => 280000, 'status' => 'pending']]);
});

it('karta nevznikne, když koncept náhled nedá; model dostane důvod', function (Closure $draft, string $text) {
    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $draft($this->draft));

    expect([$outcome->text, $outcome->isError])->toBe([InvoiceCards::NOT_PROPOSED.$text, true])
        ->and(invoiceCardStates($this->scene))->toBe([]);
})->with([
    'firma bez účtu, bezhotovostně' => [fn (string $draft) => $draft, 'Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti.'],
    'koncept cizí firmy' => [fn () => Issuing::draft(Companies::create('Svoboda'), [Issuing::freeRow()]), 'Koncept faktury neexistuje.'],
]);
