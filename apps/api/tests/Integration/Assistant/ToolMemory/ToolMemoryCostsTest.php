<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Paměť nástrojů u účtenek a nákladů (#1664, rodič #1492): `cost_id` a `job_id` z výsledku `read_receipt`
 * v dřívější zprávě Bára použije rovnou, bez nového čtení. Odvozený fake: odpověď druhého tahu je funkce, která
 * id vyčte z bloku paměti v promptu ({@see ToolMemories::remembered()}); bez paměti test spadne.
 * Pojistky v kódu zůstávají: zápis id ověří proti databázi a čtení podle `file_id` vrátí aktuální stav fotky.
 * Náklad smazat nejde (mazání jen přes akce a akce mazání nákladu není), takže „už neexistuje“ tu je náklad, který
 * mezitím dostal jiný doklad, a id z paměti, které náklad není.
 * „Teď“ je pondělí 23. 11. 2026 10:00 v pásmu firmy, druhá zpráva přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | fotka účtenky s nejasnou částkou a zakázkou, pak řemeslník řekne obojí | `clarify_cost` s `cost_id` i `job_id` z paměti, bez nového `read_receipt` |
 * | zapsaný náklad z věty a fotka s jinou částkou, Bára se zeptá, pak „nech původní“ | `read_receipt` s `cost_id` z paměti doloží fotku, částka zůstane, fotka se podruhé nečte |
 * | `cost_id` z paměti už neplatí (náklad mezitím dostal jiný doklad) nebo náklad není | instruktivní chyba se jménem čtecího nástroje, nic se nezmění, tah pokračuje |
 * | popisy `clarify_cost` a `read_receipt` | neomezují `cost_id` na tento tah |
 * | čtení podle `file_id` | dál vrátí stav fotky i s `cost_id` a fotku podruhé nečte |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;

    // Účtenka bez jisté částky a zakázky: Bára dostane `cost_id` a otevřené zakázky a zeptá se.
    $this->unclearReceipt = function (): string {
        $file = $this->turns->png('nejasna-'.uniqid());
        ToolMemories::say($this->scene, 'Tady je účtenka.', ReceiptTurns::call($file), $this->turns->receipt(['total' => null, 'job' => 'unclear']));
        TimeTravel::to($this, '2026-11-23 10:04');

        return $file;
    };

    // Otevřené zakázky z výsledku `read_receipt` v bloku paměti.
    $this->openJobs = fn (string $result): array => json_decode(explode(trim(sprintf(ReceiptOutcomeText::OPEN_JOBS, '')), $result)[1] ?? '[]', true, flags: JSON_THROW_ON_ERROR);

    // `clarify_cost` s `cost_id` a první otevřenou zakázkou z výsledku `read_receipt` v bloku paměti.
    $this->clarifyFromMemory = function (Prompt $prompt): Reply {
        $result = ToolMemories::remembered($prompt, ReadReceiptTool::NAME)['result'];
        preg_match('~cost_id ([0-9a-f-]{36})~', $result, $cost);
        $jobs = ($this->openJobs)($result);

        return Reply::withToolCall(ClarifyCostTool::NAME, [
            'cost_id' => $cost[1] ?? 'nevim', 'supplier' => null, 'purchased_on' => null, 'total' => 98760,
            'currency' => null, 'job_id' => $jobs[0]['id'] ?? null, 'overhead' => false,
        ]);
    };

    $this->row = fn (): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->first(['total', 'job_id', 'unclear_fields']));
});

afterEach(fn () => Turns::repairInserts());

it('nejasná částka a zakázka, pak je řemeslník řekne: clarify_cost s cost_id i job_id z paměti, bez nového čtení', function () {
    ($this->unclearReceipt)();

    $model = ToolMemories::say($this->scene, 'Bylo to 987,60 a patří to k té zakázce.', $this->clarifyFromMemory);

    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Náklad je upřesněný.')
        ->and(ReceiptTurns::paid($model))->toBeFalse()
        ->and(($this->row)())->toBe(['total' => 98760, 'job_id' => $this->scene->jobId, 'unclear_fields' => '[]']);
});

it('jiná částka u nákladu z věty, Bára se zeptá, pak „nech původní“: fotka se doloží k cost_id z paměti a podruhé nečte', function () {
    $cost = $this->turns->spoken(150000, 'dlažba do předsíně');
    $file = $this->turns->png('jina-castka');
    $offer = ToolMemories::say($this->scene, 'Posílám fotku.', ReceiptTurns::call($file), $this->turns->receipt(['total' => 158000, 'job' => 'job', 'job_id' => $this->scene->jobId]));
    TimeTravel::to($this, '2026-11-23 10:04');

    $model = ToolMemories::say($this->scene, 'Jo, k tomu. Nech původní.', function (Prompt $prompt) use ($file): Reply {
        preg_match('~"cost_id":"([0-9a-f-]{36})"~', ToolMemories::remembered($prompt, ReadReceiptTool::NAME)['result'], $offered);

        return ReceiptTurns::call($file, ['cost_id' => $offered[1] ?? 'nevim']);
    });

    expect(ReceiptTurns::result($offer))->toStartWith('Nic se nezapsalo ani nepřipojilo.')
        ->and(ReceiptTurns::result($model))->toStartWith('Fotka je teď doklad u nákladu z věty (cost_id '.$cost.')')
        ->and(ReceiptTurns::result($model))->toContain('Zapsaná částka zůstala 1 500 Kč, na účtence je 1 580 Kč.')
        ->and(ReceiptTurns::paid($model))->toBeFalse()
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 150000, 'origin' => 'spoken']]);
});

it('cost_id z paměti už neplatí, náklad mezitím dostal jiný doklad: chyba se jménem čtecího nástroje a nic se nezmění', function () {
    $cost = $this->turns->spoken(150000, 'dlažba do předsíně');
    $file = $this->turns->png('jina-castka');
    ToolMemories::say($this->scene, 'Posílám fotku.', ReceiptTurns::call($file), $this->turns->receipt(['total' => 158000, 'job' => 'job', 'job_id' => $this->scene->jobId]));
    $other = $this->turns->png('jiny-doklad');
    expect(CompanyActions::run($this->scene->company, new AttachCostReceipt($cost, $other, 150000, 'CZK'), actor: $this->scene->tradesman())->ok())->toBeTrue();
    TimeTravel::to($this, '2026-11-23 10:04');

    $model = ToolMemories::say($this->scene, 'Jo, k tomu.', function (Prompt $prompt) use ($file): Reply {
        preg_match('~"cost_id":"([0-9a-f-]{36})"~', ToolMemories::remembered($prompt, ReadReceiptTool::NAME)['result'], $offered);

        return ReceiptTurns::call($file, ['cost_id' => $offered[1] ?? 'nevim']);
    });

    expect(ReceiptTurns::result($model))->toStartWith('Nic se nezměnilo: tenhle náklad už doklad má')->toContain('Zavolej '.ReadReceiptTool::NAME.' jen s file_id')
        ->and(ReceiptTurns::paid($model))->toBeFalse()
        ->and(array_column($this->turns->costs(), 'file_id'))->toBe([$other])
        ->and(array_column($model->prompts(), 'purpose'))->toBe([Prompt::PURPOSE_TURN, Prompt::PURPOSE_TURN, ConversationAnswerCheck::NAME]);
});

it('id z paměti, které náklad není: clarify_cost vrátí chybu se jménem čtecího nástroje a tah pokračuje', function () {
    ($this->unclearReceipt)();

    $model = ToolMemories::say($this->scene, 'Bylo to 987,60.', function (Prompt $prompt): Reply {
        $jobs = ($this->openJobs)(ToolMemories::remembered($prompt, ReadReceiptTool::NAME)['result']);

        return Reply::withToolCall(ClarifyCostTool::NAME, [
            'cost_id' => $jobs[0]['id'] ?? 'nevim',
            'supplier' => null, 'purchased_on' => null, 'total' => 98760, 'currency' => null, 'job_id' => null, 'overhead' => false,
        ]);
    });

    expect(ReplyTurns::results($model))->toBe([[ClarifyCostTool::NOT_FOUND, true]])
        ->and(ClarifyCostTool::NOT_FOUND)->toContain(ReadReceiptTool::NAME)
        ->and(($this->row)()['total'])->toBeNull()
        ->and(array_column($model->prompts(), 'purpose'))->toBe([Prompt::PURPOSE_TURN, Prompt::PURPOSE_TURN, ConversationAnswerCheck::NAME]);
});

it('popisy clarify_cost a read_receipt neomezují cost_id na tento tah', function (string $tool) {
    $definition = app($tool)->definition();

    $text = $definition->description.$definition->parametersSchema;

    // Každá fráze zvlášť: `not->toContain(a, b)` v Pestu projde, když chybí aspoň jedna z nich.
    foreach (['z dřívějška ho neznáš', 'v tomto tahu', 'jen z výsledku'] as $phrase) {
        expect($text)->not->toContain($phrase);
    }
})->with([ClarifyCostTool::class, ReadReceiptTool::class]);

it('pojistka: čtení podle file_id dál vrátí stav fotky i s cost_id a fotku podruhé nečte', function () {
    $file = ($this->unclearReceipt)();

    $model = ToolMemories::say($this->scene, 'Bylo to 987,60 a patří to k té zakázce.', ReceiptTurns::call($file));

    expect(ReceiptTurns::result($model))->toStartWith(sprintf(ReceiptOutcomeText::EXISTS, $this->turns->costIds()[0], ''))
        ->and(ReceiptTurns::paid($model))->toBeFalse();
});
