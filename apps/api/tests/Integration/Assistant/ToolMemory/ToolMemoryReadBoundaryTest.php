<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationTrail;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Drawer\Records\Costs\CostsRecordKind;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

/*
 * Hranice čtení v paměti nástrojů (#2373, `docs/architektura/assistant-core.md`, „Jak se pozná změna“). Výsledek nástroje
 * je změněný, když po hranici zachycené před během nástroje commitla cizí událost jeho záznamů; pořadí `seq` nerozhoduje.
 * Faktura scény je na 2 375 Kč. Model se nevolá, fake. „Teď“ je pondělí 23. 11. 2026 10:00, další zpráva v 10:04.
 *
 * | Situace | Výsledek v paměti dalšího tahu |
 * |---|---|
 * | transakce A zapíše událost záznamu a necommitne; B commitne jinou událost téhož záznamu (vyšší `seq`); nástroj záznam přečte; A commitne (platba, dobropis, koncept u zakázky) | dřívější stav |
 * | čtení nákladu a pak vlastní `clarify_cost` v témže tahu | čtení je dřívější stav, výsledek zápisu beze značky |
 * | `clarify_cost` opraví náklad, tah spadne před krokem s výsledkem, jiná cesta ho opraví znovu, obnovený tah volání zopakuje | dřívější stav, není oporou částky |
 * | totéž bez cizí opravy | dřívější stav (obnovené volání hranici nedostane), není oporou částky |
 * | druhé volání z téže zprávy dostane uložený výsledek akce (`record_cost`), mezi tím cizí oprava | dřívější stav, opora není (i bez pádu tahu) |
 * | opakované `run()` pod stejným klíčem, `completed()` | stopa příkazů je počítá jako uložený výsledek; první provedení ne |
 * | obnovené volání čtení | hranice `0`, i když čte znovu |
 * | cizí událost s `tx_id` rovným hranici, o jedna nižším | dřívější stav, beze značky |
 * | záznam s hranicí vyšší, než jakou databáze zná (obnova ze zálohy) | dřívější stav |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->job = DocumentDrafts::job($this->company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu');
    $this->invoice = DocumentDrafts::create($this->company, job: $this->job);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($this->invoice, lumpSum: 237500))->ok())->toBeTrue();
    BlindFake::knows($this->invoice, 'faktura z přípravy testu');
    Turns::drainEvents();
});

/** Platba `$amount` haléřů na fakturu scény zapsaná řemeslníkem mimo tah. */
function boundaryPayment(mixed $test, int $amount): void
{
    $result = CompanyActions::run($test->company, new RecordManualPayment($test->invoice, $amount), actor: $test->scene->tradesman());
    expect($result->ok())->toBeTrue((string) $result->reason);
}

/** Náklad zakázky scény na 500 Kč zapsaný řemeslníkem mimo tah; vrátí jeho ID. */
function boundaryCost(mixed $test): string
{
    $recorded = CompanyActions::run($test->company, new RecordCost(CostOrigin::Spoken, null, $test->job, null, null, 50000, 'CZK', null, [], 'lepidlo'), actor: $test->scene->tradesman());
    $cost = CompanyActions::string($recorded->data['cost_id'] ?? null, 'Náklad se nezapsal.');
    BlindFake::knows($cost, 'náklad z přípravy testu');

    return $cost;
}

/** Volání, kterým Bára opraví náklad `$cost` na 700 Kč. */
function boundaryCorrection(string $cost): Reply
{
    return Reply::withToolCall(ClarifyCostTool::NAME, ['cost_id' => $cost, 'supplier' => null, 'purchased_on' => null, 'total' => 700, 'currency' => null, 'job_id' => null, 'overhead' => false], id: 'call_correct');
}

/** Výsledek volání `$tool` z paměti v systému tahu další zprávy (10:04). Konzumenti logu se nepouští. */
function boundaryRemembered(mixed $test, string $tool): string
{
    TimeTravel::to($test, '2026-11-23 10:04');
    $model = TradesmanTurns::ask($test->scene, 'A jak je to teď?', [Reply::withText('Podívám se.')]);

    return ToolMemories::remembered($model->prompts()[0], $tool)['result'];
}

/**
 * Nástroje, o jejichž dřívější výsledek se smí opřít částka v tahu, který začíná v 10:03 (`ToolMemory::unchangedIn()`).
 *
 * @return list<string>
 */
function boundarySupport(mixed $test): array
{
    TimeTravel::to($test, '2026-11-23 10:03');
    $turn = new AssistantTurn((string) Str::uuid7(), $test->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $test->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    return CompanyContext::run($test->company->id, function () use ($turn): array {
        $block = app(ToolMemory::class)->for($turn, app(TurnModes::class)->of(AssistantMode::Tradesman));

        return array_map(fn (ToolRecord $record): string => $record->tool_name, app(ToolMemory::class)->unchangedIn($turn, ToolMemories::promptWith($block)));
    });
}

it('commit mimo pořadí: událost transakce, kterou čtení nevidělo, výsledek označí, i když má nižší seq než poslední viděná', function (string $type, string $read) {
    $address = ['faktura' => InvoicesRecordKind::NAME.'/'.$this->invoice, 'zakázka' => JobsRecordKind::NAME.'/'.$this->job][$read];
    $payload = ['job_id' => $this->job, 'person_id' => null, 'document_id' => $this->invoice, 'original_document_id' => $this->invoice, 'source' => 'manual', 'doc_type' => 'invoice'];
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        // A: událost záznamu zapsaná a necommitnutá (nižší seq).
        $pending = $owner->table('domain_events')->insertGetId([
            'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'type' => $type, 'schema_version' => 1, 'aggregate_type' => str_contains($type, 'payment') ? 'payment' : 'document',
            'aggregate_id' => (string) Str::uuid7(), 'actor_kind' => 'system', 'causation_id' => $owner->table('action_invocations')->where('company_id', $this->company->id)->value('id'),
            'payload' => json_encode($payload), 'job_id' => $this->job,
        ], 'seq');
        // B: jiná událost téhož záznamu commitnutá hned (vyšší seq); čtení ji vidí.
        $read === 'faktura' ? boundaryPayment($this, 10000) : DocumentDrafts::create($this->company, job: $this->job);
        $visible = (int) DB::connection(Connections::OWNER)->table('domain_events')->max('seq');
        TradesmanTurns::ask($this->scene, 'Podívej se na to.', [Reply::withToolCall(GetRecordTool::NAME, ['address' => $address], id: 'call_read'), Reply::withText('Hotovo.')]);
    } finally {
        $owner->commit();
    }

    expect($pending)->toBeLessThan($visible)
        ->and(boundaryRemembered($this, GetRecordTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
})->with([
    'platba faktury' => ['payment.recorded', 'faktura'],
    'dobropis k faktuře' => ['document.issued', 'faktura'],
    'koncept u zakázky' => ['document.draft_created', 'zakázka'],
]);

it('čtení a pak vlastní zápis v témže tahu: dřívější čtení je dřívější stav, výsledek zápisu beze značky', function () {
    $cost = boundaryCost($this);
    TradesmanTurns::ask($this->scene, 'Kolik stálo to lepidlo? Bylo to sedm stovek.', [
        Reply::withToolCall(GetRecordTool::NAME, ['address' => CostsRecordKind::NAME.'/'.$cost], id: 'call_read'),
        boundaryCorrection($cost),
        Reply::withText('Hotovo.'),
    ]);
    $support = boundarySupport($this);
    TimeTravel::to($this, '2026-11-23 10:04');
    $next = TradesmanTurns::ask($this->scene, 'A jak je to teď?', [Reply::withText('Podívám se.')]);
    $written = ToolMemories::remembered($next->prompts()[0], ClarifyCostTool::NAME)['result'];

    expect(ToolMemories::remembered($next->prompts()[0], GetRecordTool::NAME)['result'])->toStartWith(ToolMemoryBlock::STALE)
        ->and($written)->toContain('700 Kč')->not->toStartWith(ToolMemoryBlock::STALE)
        ->and($support)->toBe([ClarifyCostTool::NAME]);
});

it('přehrání akce po pádu: obnovené volání dostane uložený výsledek a v dalším tahu je dřívější stav, ne opora částky', function (bool $foreign) {
    $cost = boundaryCost($this);
    // Pád po akci a před krokem s výsledkem: obnovené volání pak vrátí uložený výsledek akce.
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    $replies = [boundaryCorrection($cost), Reply::withText('Hotovo.')];

    expect(fn () => TradesmanTurns::ask($this->scene, 'To lepidlo bylo za sedm stovek.', $replies))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    if ($foreign) {
        $version = (int) CompanyContext::run($this->company->id, fn () => DB::table('costs')->where('id', $cost)->value('version'));
        expect(CompanyActions::run($this->company, new CorrectCost($cost, $version, 90000), actor: $this->scene->tradesman())->ok())->toBeTrue();
    }
    TradesmanTurns::run($this->scene);
    $stored = collect(ToolMemories::records($this->company))->where('tool_name', ClarifyCostTool::NAME);

    expect($stored)->toHaveCount(1)
        // Opravu nástroj po obnově nezopakuje, náklad ale do výsledku čte znovu.
        ->and($stored->first()->result)->toContain($foreign ? '900 Kč' : '700 Kč')
        ->and(boundarySupport($this))->toBe([])
        ->and(boundaryRemembered($this, ClarifyCostTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
})->with(['s cizí opravou mezi pádem a obnovou' => [true], 'bez cizí opravy' => [false]]);

it('uložený výsledek akce vrácený druhému volání z téže zprávy je v dalším tahu dřívější stav, i když tah nespadl', function () {
    $cost = fn (): Reply => Reply::withToolCall(RecordCostTool::NAME, ['job_id' => $this->job, 'overhead' => false, 'total' => 500, 'currency' => 'CZK', 'description' => 'lepidlo', 'purchased_on' => null]);
    // Mezi dvěma voláními náklad někdo opraví na 700 Kč: druhé volání se stejným klíčem ze zprávy vrátí starých 500 Kč.
    $corrected = function () use ($cost): Reply {
        $row = CompanyContext::run($this->company->id, fn () => DB::table('costs')->first(['id', 'version']));
        expect(CompanyActions::run($this->company, new CorrectCost($row->id, $row->version, 70000), actor: $this->scene->tradesman())->ok())->toBeTrue();

        return $cost();
    };

    TradesmanTurns::ask($this->scene, 'Zapiš lepidlo za pět stovek.', [$cost(), $corrected, Reply::withText('Hotovo.')]);
    $stored = collect(ToolMemories::records($this->company))->where('tool_name', RecordCostTool::NAME)->values();

    expect($stored)->toHaveCount(2)
        ->and($stored[1]->result)->toContain('Náklad už je zapsaný')->toContain('500 Kč')
        ->and($stored[1]->about['boundary'] ?? null)->toBe('0')
        ->and(boundarySupport($this))->toBe([])
        ->and(boundaryRemembered($this, RecordCostTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
});

it('stopa příkazů pozná uložený výsledek: z opakovaného `run()` i z `completed()`, první provedení jím není', function () {
    $actions = app(Actions::class);
    $trail = app(InvocationTrail::class);
    $payment = new RecordManualPayment($this->invoice, 10000);
    $mark = $trail->mark();
    $counts = [$trail->replays()];

    $first = $actions->run($this->scene->tradesman(), $payment, 'boundary-trail');
    $counts[] = $trail->replays();
    $second = $actions->run($this->scene->tradesman(), $payment, 'boundary-trail');
    $counts[] = $trail->replays();
    $done = $actions->completed($this->scene->tradesman(), RecordManualPayment::class, 'boundary-trail');
    $counts[] = $trail->replays();

    expect($first->ok())->toBeTrue((string) $first->reason)
        ->and([$second->replayed, $done?->invocationId])->toBe([true, $first->invocationId])
        ->and(array_map(fn (int $count): int => $count - $counts[0], $counts))->toBe([0, 0, 1, 2])
        ->and($trail->since($mark))->toBe([$first->invocationId]);
});

it('obnovené volání čtení hranici nedostane, i když čte znovu', function () {
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    $replies = [Reply::withToolCall(GetRecordTool::NAME, ['address' => InvoicesRecordKind::NAME.'/'.$this->invoice], id: 'call_read'), Reply::withText('Hotovo.')];

    expect(fn () => TradesmanTurns::ask($this->scene, 'Podívej se na to.', $replies))->toThrow(TurnFailed::class);
    $crashed = ToolMemories::records($this->company)[0]->about['boundary'] ?? null;
    Turns::repairInserts();
    TradesmanTurns::run($this->scene);

    expect($crashed)->not->toBe('0')
        ->and(array_map(fn (ToolRecord $record) => $record->about['boundary'] ?? null, ToolMemories::records($this->company)))->toBe(['0']);
});

it('cizí událost z transakce na hranici výsledek označí, z transakce pod hranicí ne', function () {
    TradesmanTurns::ask($this->scene, 'Podívej se na to.', [Reply::withToolCall(GetRecordTool::NAME, ['address' => InvoicesRecordKind::NAME.'/'.$this->invoice], id: 'call_read'), Reply::withText('Hotovo.')]);
    boundaryPayment($this, 10000);
    $paid = (int) DB::connection(Connections::OWNER)->table('domain_events')->where('company_id', $this->company->id)->where('type', 'payment.recorded')->orderByDesc('seq')->selectRaw('tx_id::text as tx')->value('tx');
    $stale = function (int $boundary): bool {
        $about = json_encode(['boundary' => (string) $boundary, 'ids' => [$this->invoice], 'actions' => []], JSON_THROW_ON_ERROR);
        CompanyContext::run($this->company->id, fn () => DB::connection(Connections::LOG)->table('assistant_tool_records')->update(['about' => $about]), Connections::LOG);
        $turn = new AssistantTurn((string) Str::uuid7(), $this->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now()->addMinutes(3));

        return str_contains((string) CompanyContext::run($this->company->id, fn () => app(ToolMemory::class)->for($turn, app(TurnModes::class)->of(AssistantMode::Tradesman))?->text), ToolMemoryBlock::STALE);
    };

    expect($paid)->toBeGreaterThan(0)
        ->and([$stale($paid), $stale($paid + 1)])->toBe([true, false]);
});

it('hranice vyšší než transakce, které databáze zná (obnova ze zálohy), znamená dřívější stav', function () {
    TradesmanTurns::ask($this->scene, 'Podívej se na to.', [Reply::withToolCall(GetRecordTool::NAME, ['address' => InvoicesRecordKind::NAME.'/'.$this->invoice], id: 'call_read'), Reply::withText('Hotovo.')]);
    $about = json_encode(['boundary' => '9000000000000000000', 'ids' => [$this->invoice], 'actions' => []], JSON_THROW_ON_ERROR);
    CompanyContext::run($this->company->id, fn () => DB::connection(Connections::LOG)->table('assistant_tool_records')->update(['about' => $about]), Connections::LOG);

    expect(boundaryRemembered($this, GetRecordTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
});
