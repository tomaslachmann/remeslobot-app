<?php

use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Documents\Actions\RecordManualPayment;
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
use Tests\Support\Risk\GrantedAreas;

/*
 * Hranice čtení v paměti nástrojů (#2373, `docs/architektura/assistant-core.md`, „Jak se pozná změna“). Výsledek nástroje
 * je změněný, když po hranici zachycené před během nástroje commitla cizí událost jeho záznamů; pořadí `seq` nerozhoduje.
 * Faktura scény je na 2 375 Kč. Model se nevolá, fake. „Teď“ je pondělí 23. 11. 2026 10:00, další zpráva v 10:04.
 *
 * | Situace | Výsledek v paměti dalšího tahu |
 * |---|---|
 * | transakce A zapíše událost záznamu a necommitne; B commitne jinou událost téhož záznamu (vyšší `seq`); nástroj záznam přečte; A commitne (platba, dobropis, koncept u zakázky) | dřívější stav |
 * | čtení faktury a pak vlastní `record_payment` v témže tahu | čtení je dřívější stav, výsledek platby beze značky |
 * | `record_payment` zapíše platbu, tah spadne před krokem s výsledkem, jiná cesta zapíše další platbu, obnovený tah volání zopakuje | dřívější stav, není oporou částky |
 * | totéž bez cizí platby | dřívější stav (obnovené volání hranici nedostane), není oporou částky |
 * | druhé volání z téže zprávy dostane uložený výsledek akce (`record_cost`), mezi tím cizí oprava | dřívější stav, opora není (i bez pádu tahu) |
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
        $prompt = new Prompt(system: "Rozhovor.\n\n".$block, messages: [Message::user('{}')], purpose: Prompt::PURPOSE_TURN);

        return array_map(fn (ToolRecord $record): string => $record->tool_name, app(ToolMemory::class)->unchangedIn($turn, $prompt));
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
    GrantedAreas::install(true, onlyType: RecordManualPayment::class);
    TradesmanTurns::ask($this->scene, 'Kolik zbývá? Zapiš tisícovku.', [
        Reply::withToolCall(GetRecordTool::NAME, ['address' => InvoicesRecordKind::NAME.'/'.$this->invoice], id: 'call_read'),
        Reply::withToolCall(RecordPaymentTool::NAME, ['document_number' => null, 'amount' => 1000, 'another_instalment' => false, 'job_id' => $this->job], id: 'call_pay'),
        Reply::withText('Hotovo.'),
    ]);
    $support = boundarySupport($this);
    TimeTravel::to($this, '2026-11-23 10:04');
    $next = TradesmanTurns::ask($this->scene, 'A jak je to teď?', [Reply::withText('Podívám se.')]);
    $paid = ToolMemories::remembered($next->prompts()[0], RecordPaymentTool::NAME)['result'];

    expect(ToolMemories::remembered($next->prompts()[0], GetRecordTool::NAME)['result'])->toStartWith(ToolMemoryBlock::STALE)
        ->and($paid)->toContain('Na dokladu zbývá zaplatit 1 375 Kč.')->not->toStartWith(ToolMemoryBlock::STALE)
        ->and($support)->toBe([RecordPaymentTool::NAME]);
});

it('přehrání akce po pádu: obnovené volání dostane uložený výsledek a v dalším tahu je dřívější stav, ne opora částky', function (bool $foreign) {
    GrantedAreas::install(true, onlyType: RecordManualPayment::class);
    // Pád po akci a před zprávou řemeslníkovi: obnovené volání pak vrátí uložený výsledek akce (se zprávou by ho nástroj odmítl jako zdvojené).
    Turns::breakInserts('proposals');
    $replies = [Reply::withToolCall(RecordPaymentTool::NAME, ['document_number' => null, 'amount' => 1000, 'another_instalment' => false, 'job_id' => $this->job], id: 'call_pay'), Reply::withText('Hotovo.')];

    expect(fn () => TradesmanTurns::ask($this->scene, 'Zapiš tisícovku.', $replies))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    if ($foreign) {
        boundaryPayment($this, 10000);
    }
    TradesmanTurns::run($this->scene);
    $stored = collect(ToolMemories::records($this->company))->where('tool_name', RecordPaymentTool::NAME);

    expect($stored)->toHaveCount(1)
        ->and($stored->first()->result)->toContain('Na dokladu zbývá zaplatit 1 375 Kč.')
        ->and(boundarySupport($this))->toBe([])
        ->and(boundaryRemembered($this, RecordPaymentTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
})->with(['s cizí platbou mezi pádem a obnovou' => [true], 'bez cizí platby' => [false]]);

it('uložený výsledek akce vrácený druhému volání z téže zprávy je v dalším tahu dřívější stav, i když tah nespadl', function (?string $description) {
    $cost = fn (?string $said): Reply => Reply::withToolCall(RecordCostTool::NAME, ['job_id' => $this->job, 'overhead' => false, 'total' => 500, 'currency' => 'CZK', 'description' => $said ?? 'lepidlo', 'purchased_on' => null]);
    // Mezi dvěma voláními náklad někdo opraví na 700 Kč: druhé volání se stejným klíčem ze zprávy vrátí starých 500 Kč.
    $corrected = function () use ($cost, $description): Reply {
        $row = CompanyContext::run($this->company->id, fn () => DB::table('costs')->first(['id', 'version']));
        expect(CompanyActions::run($this->company, new CorrectCost($row->id, $row->version, 70000), actor: $this->scene->tradesman())->ok())->toBeTrue();

        return $cost($description);
    };

    TradesmanTurns::ask($this->scene, 'Zapiš lepidlo za pět stovek.', [$cost(null), $corrected, Reply::withText('Hotovo.')]);
    $stored = collect(ToolMemories::records($this->company))->where('tool_name', RecordCostTool::NAME)->values();

    expect($stored)->toHaveCount(2)
        ->and($stored[1]->result)->toContain('Náklad už je zapsaný')->toContain('500 Kč')
        ->and($stored[1]->about['boundary'] ?? null)->toBe('0')
        ->and(boundarySupport($this))->toBe([])
        ->and(boundaryRemembered($this, RecordCostTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
})->with(['stejný vstup (akce vrátí uložený výsledek)' => [null], 'jiný popis (konflikt klíče, uložený výsledek z `completed()`)' => ['lepidlo na dlažbu']]);

it('hranice vyšší než transakce, které databáze zná (obnova ze zálohy), znamená dřívější stav', function () {
    TradesmanTurns::ask($this->scene, 'Podívej se na to.', [Reply::withToolCall(GetRecordTool::NAME, ['address' => InvoicesRecordKind::NAME.'/'.$this->invoice], id: 'call_read'), Reply::withText('Hotovo.')]);
    $about = json_encode(['boundary' => '9000000000000000000', 'ids' => [$this->invoice], 'actions' => []], JSON_THROW_ON_ERROR);
    CompanyContext::run($this->company->id, fn () => DB::connection(Connections::LOG)->table('assistant_tool_records')->update(['about' => $about]), Connections::LOG);

    expect(boundaryRemembered($this, GetRecordTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
});
