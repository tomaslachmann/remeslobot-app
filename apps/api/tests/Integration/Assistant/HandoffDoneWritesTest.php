<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Risk\GrantedAreas;

/*
 * Předání po neúspěšném tahu řekne, co se v tahu provedlo (#1726). Řádky tabulky chování z ticketu v režimu řemeslník
 * nad skutečným režimem s fake modelem: tah skončí zálohou `unfinished_reply` (odpověď useknutá i po výtkách) a karta
 * předání nese věty o zápisech bez bloku (náklad) a odkazy na čekající karty.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; v rozhovoru ji Bára má z hledání (search_records), test ten krok vynechává');

    $this->cost = Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId,
        'overhead' => false,
        'total' => 200000,
        'currency' => 'CZK',
        'description' => 'cesta k Novákovi',
        'purchased_on' => null,
    ], id: 'call_cost');

    /** Tah, který po `$replies` skončí useknutou odpovědí i po výtkách, a obsah předání (bez klíče `kind`). */
    $this->failedTurn = function (array $replies): array {
        $cut = new Reply([new Text('Zapsala jsem')], StopReason::MaxTokens);
        TradesmanTurns::ask($this->scene, 'Přidej náklad za cestu k Novákovi 2000 Kč.', [...$replies, ...array_fill(0, TurnLoop::MAX_RETURNED_ANSWERS + 2, $cut)]);
        $handoffs = Turns::handoffs($this->scene->company);
        expect($handoffs)->toHaveCount(1)
            ->and($handoffs[0]['payload']['reason'])->toBe('unfinished_reply');

        return $handoffs[0]['payload'];
    };
});

afterEach(fn () => Turns::repairInserts());

it('tah zapsal náklad a pak se odpověď nepovedla: karta předání řekne, že náklad je zapsaný', function () {
    $payload = ($this->failedTurn)([$this->cost]);

    expect($payload['done_writes'])->toBe(['Náklad je zapsaný: 2 000 Kč (cesta k Novákovi).'])
        ->and($payload)->not->toHaveKey('waiting_cards')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->count()))->toBe(1);
});

it('tah nic nezapsal: karta předání je jako dnes, bez nových polí', function () {
    $payload = ($this->failedTurn)([]);

    expect($payload)->not->toHaveKey('done_writes')
        ->and($payload)->not->toHaveKey('waiting_cards')
        ->and(array_keys($payload))->toEqualCanonicalizing(['reason', 'after_input_id', 'last_input_id', 'pending_tools', 'customer_notified']);
});

it('tah založil kartu ke schválení: předání na ni odkáže a nezdvojí ji, věta o ní se nepíše', function () {
    // Otázka v rozhovoru kartu nezakládá (#1816), kartu tu založí dohoda.
    $rule = ['kind' => 'free', 'sentence' => 'Cestu k Novákům počítej vždycky.', 'scope' => 'company', 'about_price_or_discount' => false];
    $payload = ($this->failedTurn)([Reply::withToolCall(ProposeRuleTool::NAME, $rule, id: 'call_rule'), $this->cost]);
    $cards = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->pluck('id')->all());

    expect($cards)->toHaveCount(1)
        ->and($payload['waiting_cards'])->toBe($cards)
        ->and($payload['done_writes'])->toBe(['Náklad je zapsaný: 2 000 Kč (cesta k Novákovi).']);
});

it('zápis bez odpovědi: věta o něm je na kartě předání (platba s částkou a dokladem, paměť)', function (string $tool, Closure $input, string $sentence) {
    GrantedAreas::install(true, onlyType: RecordManualPayment::class);
    $job = DocumentDrafts::job($this->scene->company);
    BlindFake::knows($job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání, test ten krok vynechává');
    $document = DocumentDrafts::create($this->scene->company, job: $job);
    CompanyActions::run($this->scene->company, new IssueDocumentContent($document, lumpSum: 500000));

    $payload = ($this->failedTurn)([Reply::withToolCall($tool, $input($job), id: 'call_write')]);

    expect($payload['done_writes'])->toHaveCount(1)
        ->and($payload['done_writes'][0])->toStartWith($sentence)
        // Oznámení „proveď a oznam“ není karta k rozhodnutí.
        ->and($payload)->not->toHaveKey('waiting_cards');
})->with([
    'platba' => [RecordPaymentTool::NAME, fn (string $job) => ['job_id' => $job, 'document_number' => null, 'amount' => 100000, 'another_instalment' => false], 'Platba 1 000 Kč je zapsaná k dokladu č. '],
    'paměť' => [RememberTool::NAME, fn () => ['subject' => 'none', 'kind' => 'fact', 'text' => 'Klíče jsou pod rohožkou.', 'affects_customer_or_money' => false, 'about_money' => false], 'Jedna věc je zapamatovaná.'],
]);

it('platba bez povolené oblasti peníze je karta ke schválení: věta o zapsané platbě není, karta je ve waiting_cards', function () {
    GrantedAreas::install(false, onlyType: RecordManualPayment::class);
    $job = DocumentDrafts::job($this->scene->company);
    BlindFake::knows($job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání, test ten krok vynechává');
    CompanyActions::run($this->scene->company, new IssueDocumentContent(DocumentDrafts::create($this->scene->company, job: $job), lumpSum: 500000));

    $payload = ($this->failedTurn)([Reply::withToolCall(RecordPaymentTool::NAME, ['job_id' => $job, 'document_number' => null, 'amount' => 100000, 'another_instalment' => false], id: 'call_pay')]);

    expect($payload)->not->toHaveKey('done_writes')
        ->and($payload['waiting_cards'])->toHaveCount(1)
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('payments')->count()))->toBe(0);
});

it('dva různé zápisy se stejnou větou jsou dva řádky přehledu a karta vznikne', function () {
    $remember = fn (string $text, string $id) => Reply::withToolCall(RememberTool::NAME, ['subject' => 'none', 'kind' => 'fact', 'text' => $text, 'affects_customer_or_money' => false, 'about_money' => false], id: $id);

    $payload = ($this->failedTurn)([$remember('Klíče jsou pod rohožkou.', 'call_a'), $remember('Pes se jmenuje Rex.', 'call_b')]);

    expect($payload['done_writes'])->toBe(['Jedna věc je zapamatovaná.', 'Jedna věc je zapamatovaná.']);
});
