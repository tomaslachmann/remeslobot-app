<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Baseline\TurnMeter;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\Support\Risk\GrantedAreas;

/*
 * Výchozí měření jádra (#2386): kolik práce stojí jeden tah řemeslníka se slepým fake modelem, bez klíčů a útraty.
 * Tabulka a výklad sloupců jsou v `docs/architektura/assistant-core.md` (Výchozí čísla); zopakuje ho
 * `docker compose run --rm test vendor/bin/pest tests/Integration/Assistant/Baseline`, řádky jdou na chybový výstup.
 *
 * Stropy tu nejsou (limity se stanoví až z naměřených čísel); test hlídá jen, že měří to, co tvrdí.
 */

uses(CleanDatabase::class);

// Spouštěč času tahů z `TimeTravel::to()` by jinak zůstal dalšímu souboru testů.
afterEach(fn () => Turns::repairInserts());

/** Scéna s vystavenou fakturou zakázky; vrátí scénu, zakázku a fakturu. */
function baselineScene(mixed $test): array
{
    TimeTravel::to($test, '2026-11-23 10:00');
    TradesmanTurns::install();
    $scene = Appointments::scene();
    $job = DocumentDrafts::job($scene->company);
    $invoice = DocumentDrafts::create($scene->company, job: $job);
    expect(CompanyActions::run($scene->company, new IssueDocumentContent($invoice, lumpSum: 237500))->ok())->toBeTrue();
    BlindFake::knows($job, 'zakázka z přípravy testu');
    BlindFake::knows($invoice, 'faktura z přípravy testu');
    Turns::drainEvents();

    return [$scene, $job, $invoice];
}

/** Volání nástroje `$tool` nad scénou. */
function baselineCall(string $tool, string $job, string $invoice): Reply
{
    return Reply::withToolCall($tool, match ($tool) {
        GetRecordTool::NAME => ['address' => InvoicesRecordKind::NAME.'/'.$invoice],
        ListRecordsTool::NAME => ['kind' => InvoicesRecordKind::NAME],
        GetTotalTool::NAME => ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED],
        RecordPaymentTool::NAME => ['document_number' => null, 'amount' => 1000, 'another_instalment' => false, 'job_id' => $job],
    }, id: 'call_measured');
}

it('změří tah řemeslníka', function (string $scenario, ?string $tool, ?string $earlier, int $checks, ?array $verdicts = null) {
    [$scene, $job, $invoice] = baselineScene($this);
    // Testovací druh s mírou a svolení k platbě jen tam, kde je scénář potřebuje: jinde by zvětšovaly prompt.
    if ($tool === GetTotalTool::NAME) {
        SummedRecordKind::register();
        app()->forgetInstance(TurnTools::class);
    }
    if ($tool === RecordPaymentTool::NAME) {
        GrantedAreas::install(true, onlyType: RecordManualPayment::class);
        Turns::drainEvents();
    }
    if ($earlier !== null) {
        TradesmanTurns::ask($scene, 'Podívej se na to.', [baselineCall($earlier, $job, $invoice), Reply::withText('Hotovo.')]);
        TimeTravel::to($this, '2026-11-23 10:04');
    }
    $replies = [...($tool === null ? [] : [baselineCall($tool, $job, $invoice)]), Reply::withText('Hotovo.')];

    [$cost, $model] = TurnMeter::measure($scene, $replies, $verdicts);

    $rounds = count($replies);
    expect($cost->rounds)->toBe($rounds)
        ->and($cost->purposes)->toBe([...array_fill(0, $rounds, Prompt::PURPOSE_TURN), ...array_fill(0, $checks, ConversationAnswerCheck::NAME)])
        ->and($cost->contextQueries)->toBeGreaterThan(0)
        ->and($cost->checkQueries > 0)->toBe($checks > 0)
        ->and($cost->toolQueries > 0)->toBe($tool !== null);
    if ($tool !== null) {
        // Druhé volání modelu nese výsledek nástroje: chyba by znamenala, že se měřila jiná cesta.
        $messages = $model->prompts()[1]->messages;
        expect(end($messages)->content[0])->toBeInstanceOf(ToolResult::class)->isError->toBeFalse();
    }

    fwrite(STDERR, "\n".$cost->row($scenario)."\n");
})->with([
    'bez nástroje' => ['bez nástroje', null, null, 0],
    'čtení záznamu' => ['čtení záznamu', GetRecordTool::NAME, null, 1],
    'nález, který opakování nepotvrdí' => ['čtení záznamu, nález kontroly nepotvrzený opakováním', GetRecordTool::NAME, null, 2, [ReplyTurns::checkFinds('Hotovo.'), ReplyTurns::checkPasses()]],
    'výpis' => ['výpis', ListRecordsTool::NAME, null, 1],
    'součet' => ['součet (`get_total`)', GetTotalTool::NAME, null, 1],
    'zápis akcí' => ['zápis akcí (`record_payment`)', RecordPaymentTool::NAME, null, 0],
    'další tah s pamětí' => ['další tah po čtení záznamu', null, GetRecordTool::NAME, 1],
]);
