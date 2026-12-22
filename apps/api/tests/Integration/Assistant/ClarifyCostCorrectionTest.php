<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Handoff\DoneWrites\ClarifyCost\ClarifyCostSummary;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\ClarifyCost\CostCorrection;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostOrigin;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Oprava částky, popisu a dne nákupu nákladu z věty (#1545, story #65) a zakázky nákladu z věty i z účtenky (#1462): tentýž nástroj `clarify_cost` jako upřesnění
 * (nástroj na entitu), akce `CorrectCost`. Bára opravuje sama na výslovný pokyn (zakladatel 25. 11. 2026), bez karty.
 * Co řemeslník řekl, pozná model (měří eval); kód hlídá meze, stejnou hodnotu a údaje přečtené z fotky.
 * „Teď“ je pondělí 23. 11. 2026 10:00 v pásmu firmy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Ta cesta byla za 2 500, ne 2 000“ (cost_id z paměti) | částka téhož nákladu 2 500, událost s 2 000, nový náklad nevznikne |
 * | oprava na stejnou hodnotu | beze změny, bez události |
 * | popis a den nákupu | opravené, událost s kódy údajů |
 * | budoucí den, nesmyslná částka, prázdný popis | odmítnuto s důvodem, nic se nezmění |
 * | náklad z fotky (jistě přečtený údaj, popis) | odmítnuto, platí účtenka |
 * | účtenka s nejasnou zakázkou a popisem | zakázka se upřesní, popis se odmítne zvlášť |
 * | souběh (verze se mezitím posunula) | věta o souběhu, nic se nezmění |
 * | náklad cizí firmy | nenalezený, nic se nezmění |
 * | „doklad nemám“ s nejasným údajem (#1550) | údaj se upřesní, volba se odmítne zvlášť; sama projde a účtenka z fotky ji odmítne |
 * | obnovené upřesnění účtenky | vezme hotové upřesnění, ne opravu |
 * | náklad z věty s doloženou fotkou | opraví se (zakladatel 8. 12. 2026: „Povolit opravu“) |
 * | dodavatel, měna | odmítnuto, nic se nezmění; stejná hodnota z paměti nevadí |
 * | „Tu cestu přesuň k Malému“, do režie, z režie (#1462) | tentýž náklad u jiné zakázky, částka a cost_id zůstanou, událost se starou i novou zakázkou |
 * | účtenka z fotky s jistou zakázkou (#1462) | přeřadí se, přečtené údaje, fotka i nejasné údaje zůstanou |
 * | zakázka i režie zároveň | odmítnuto, nic se nezmění |
 * | obnovený tah | vezme hotovou opravu, podruhé nic nezapíše |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->owner = Actor::assistantFor($this->scene->company->id, $this->scene->workerId);

    $this->input = fn (string $cost, array $input = []): array => [
        'cost_id' => $cost, 'supplier' => null, 'purchased_on' => null, 'total' => null, 'currency' => null, 'job_id' => null, 'overhead' => false, ...$input,
    ];
    $this->correct = fn (string $cost, array $input, ?Closure $run = null): ToolOutcome => RecordTools::call(
        $run === null ? RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner) : $run(), ClarifyCostTool::NAME, ($this->input)($cost, $input),
    );
    $this->row = fn (string $id): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->where('id', $id)
        ->first(['total', 'description', 'purchased_on', 'job_id', 'version']));
    $this->corrected = fn (): array => CompanyActions::events($this->scene->company, 'cost.corrected');

    // Účtenka z fotky přečtená bez `$unclear` (ty zůstanou prázdné).
    $this->photoCost = function (array $unclear, ?string $job = null): string {
        $read = ['purchased_on' => '2026-11-20', 'total' => 123450];
        $value = fn (string $field) => in_array($field, $unclear, true) ? null : ($read[$field] ?? null);
        $recorded = CompanyActions::run($this->scene->company, new RecordCost(
            CostOrigin::ReceiptPhoto, $this->turns->png('uctenka-'.implode('-', $unclear)), $job, 'Hornbach Brno', $value('purchased_on'), $value('total'), 'CZK', 21425, $unclear,
        ), actor: $this->scene->tradesman());
        $cost = CompanyActions::string($recorded->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
        BlindFake::knows($cost, 'účtenka z přípravy testu; v rozhovoru je cost_id ve výsledku read_receipt');

        return $cost;
    };
});

afterEach(fn () => Turns::repairInserts());

it('„ta cesta byla za 2 500, ne 2 000“ s cost_id z paměti opraví tentýž náklad a událost nese starou částku', function () {
    ToolMemories::say($this->scene, 'Zapiš cestu k Novákovi 2 000 Kč.', Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId, 'overhead' => false, 'total' => 2000, 'currency' => 'CZK', 'description' => 'cesta k Novákovi', 'purchased_on' => null,
    ]));
    TimeTravel::to($this, '2026-11-23 10:03');

    $model = ToolMemories::say($this->scene, 'Ta cesta byla za 2 500, ne 2 000.', function (Prompt $prompt): Reply {
        preg_match('~cost_id ([0-9a-f-]{36})~', ToolMemories::remembered($prompt, RecordCostTool::NAME)['result'], $cost);

        return Reply::withToolCall(ClarifyCostTool::NAME, ($this->input)($cost[1] ?? 'nevim', ['total' => 2500]));
    });
    $id = $this->turns->costIds()[0];

    expect(ReplyTurns::results($model))->toBe([[sprintf(CostCorrection::CORRECTED, json_encode([
        'description' => 'cesta k Novákovi', 'purchased_on' => '2026-11-23', 'total' => '2 500 Kč', 'job' => ['id' => $this->scene->jobId, 'title' => $this->turns->jobTitle()],
    ], JSON_UNESCAPED_UNICODE)), false]])
        ->and($this->turns->costIds())->toBe([$id])
        ->and(($this->row)($id))->toMatchArray(['total' => 250000, 'version' => 2])
        ->and(($this->corrected)())->toEqual([['type' => 'cost.corrected', 'aggregate_id' => $id, 'payload' => [
            'fields' => ['total'], 'previous_total' => 200000, 'total' => 250000, 'currency' => 'czk', 'previous_job_id' => $this->scene->jobId, 'job_id' => $this->scene->jobId, 'cost_only' => false, 'no_receipt' => false,
        ]]]);
});

it('popis a den nákupu opraví a karta předání řekne, že je náklad opravený', function () {
    $cost = $this->turns->spoken(200000);

    $outcome = ($this->correct)($cost, ['description' => ' cesta do Brna ', 'purchased_on' => '2026-11-20', 'job_id' => $this->scene->jobId]);
    $result = CompanyActions::run($this->scene->company, new CorrectCost($cost, 2, 210000), actor: $this->scene->tradesman());
    $sentence = CompanyContext::run($this->scene->company->id, fn () => (new ClarifyCostSummary)->sentence($result, RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner)->turn));

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Náklad je opravený.')->toContain('"description":"cesta do Brna"', '"purchased_on":"2026-11-20"')
        ->and(($this->row)($cost))->toMatchArray(['description' => 'cesta do Brna', 'purchased_on' => '2026-11-20', 'job_id' => $this->scene->jobId])
        ->and(array_column(array_column(($this->corrected)(), 'payload'), 'fields'))->toBe([['description', 'purchased_on'], ['total']])
        ->and($sentence)->toBe('Náklad 2 100 Kč (cesta do Brna) je opravený.');
});

it('oprava na stejnou hodnotu nic nezmění a nic nezapíše', function (array $input) {
    $cost = $this->turns->spoken(200000);

    $outcome = ($this->correct)($cost, array_map(fn (mixed $value) => $value === 'JOB' ? strtoupper($this->scene->jobId) : $value, $input));

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Nic se nezměnilo: poslané údaje už na nákladu takhle jsou.')
        ->and(($this->row)($cost))->toMatchArray(['total' => 200000, 'version' => 1])
        ->and(($this->corrected)())->toBe([]);
})->with([
    'stejná částka' => [['total' => 2000]],
    'stejný popis a den' => [['description' => 'cesta k Novákovi', 'purchased_on' => '2026-11-23']],
    'jen stejná měna z paměti' => [['currency' => 'czk']],
    'stejná zakázka z paměti' => [['job_id' => 'JOB']],
]);

it('údaj mimo meze odmítne s důvodem akce a nic nezmění', function (array $input, string $reason) {
    $cost = $this->turns->spoken(200000);

    $outcome = ($this->correct)($cost, $input);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toStartWith(CostCorrection::NOT_CHANGED.$reason)
        ->and(($this->row)($cost))->toMatchArray(['total' => 200000, 'description' => 'cesta k Novákovi', 'purchased_on' => '2026-11-23', 'version' => 1])
        ->and(($this->corrected)())->toBe([]);
})->with([
    'budoucí den' => [['purchased_on' => '2026-11-24'], 'Datum nákupu musí být'],
    'nulová částka' => [['total' => 0], 'Částka musí být kladná'],
    'prázdný popis' => [['description' => '   '], 'Krátce popiš náklad'],
    'dlouhý popis' => [['description' => str_repeat('a', RecordCost::DESCRIPTION_LIMIT + 1)], 'Krátce popiš náklad'],
]);

it('dodavatele ani měnu jistého nákladu nezmění, ani se zakázkou, a řekne, co opravit jde', function (array $input, string $fields) {
    $cost = $this->turns->spoken(200000);

    $outcome = ($this->correct)($cost, ['total' => 2500, ...$input]);

    expect([$outcome->text, $outcome->isError])->toBe([sprintf(CostCorrection::NOT_CORRECTABLE, $fields), true])
        ->and(($this->row)($cost))->toMatchArray(['total' => 200000, 'job_id' => $this->scene->jobId, 'version' => 1]);
})->with([
    'dodavatel' => [['supplier' => 'Shell'], 'supplier'],
    'měna' => [['currency' => 'EUR'], 'currency'],
    'dodavatel i režie' => [['supplier' => 'Shell', 'overhead' => true], 'supplier'],
]);

it('„tu cestu přesuň k Malému“ přeřadí tentýž náklad; částka, cost_id i doklad zůstanou a událost nese obě zakázky', function () {
    $cost = $this->turns->spoken(200000);
    $file = $this->turns->png('doklad-k-ceste');
    CompanyActions::run($this->scene->company, new AttachCostReceipt($cost, $file, 200000, 'CZK', 200000, 'CZK'), actor: $this->scene->tradesman());
    $other = Jobs::create($this->scene->company, People::create($this->scene->company, 'Pavel Malý', '+420602555997'), 'Střecha u Malého');
    BlindFake::knows($other, 'zakázka, kterou řemeslník řekl; Bára ji má z hledání, test ten krok vynechává');

    $outcome = ($this->correct)($cost, ['job_id' => strtoupper($other), 'total' => 2000]);
    $result = CompanyActions::run($this->scene->company, new CorrectCost($cost, 3, overhead: true), actor: $this->scene->tradesman());
    $sentence = CompanyContext::run($this->scene->company->id, fn () => (new ClarifyCostSummary)->sentence($result, RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner)->turn));

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Náklad je opravený.')->toContain('"title":"Střecha u Malého"', '"total":"2 000 Kč"')
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => null, 'total' => 200000, 'origin' => 'spoken']])
        ->and(($this->corrected)())->toEqual([
            ['type' => 'cost.corrected', 'aggregate_id' => $cost, 'payload' => [
                'fields' => ['job'], 'previous_total' => 200000, 'total' => 200000, 'currency' => 'czk', 'previous_job_id' => $this->scene->jobId, 'job_id' => $other, 'cost_only' => false, 'no_receipt' => false,
            ]],
            ['type' => 'cost.corrected', 'aggregate_id' => $cost, 'payload' => [
                'fields' => ['job'], 'previous_total' => 200000, 'total' => 200000, 'currency' => 'czk', 'previous_job_id' => $other, 'job_id' => null, 'cost_only' => false, 'no_receipt' => false,
            ]],
        ])
        ->and($sentence)->toBe('Náklad 2 000 Kč (cesta k Novákovi) je opravený.');
});

it('do režie a z režie k zakázce přesune tentýž náklad', function () {
    $onJob = $this->turns->spoken(200000);
    $overhead = $this->turns->spoken(50000, 'telefon', job: false);

    $toOverhead = ($this->correct)($onJob, ['overhead' => true]);
    $toJob = ($this->correct)($overhead, ['job_id' => $this->scene->jobId]);

    expect([$toOverhead->isError, $toJob->isError])->toBe([false, false])
        ->and(($this->row)($onJob))->toMatchArray(['total' => 200000, 'job_id' => null, 'version' => 2])
        ->and(($this->row)($overhead))->toMatchArray(['total' => 50000, 'job_id' => $this->scene->jobId, 'version' => 2])
        ->and($this->turns->costIds())->toHaveCount(2);
});

it('zakázka i režie zároveň je rozpor: odmítne a nic nezmění', function (bool $job) {
    $cost = $this->turns->spoken(200000, job: $job);

    $outcome = ($this->correct)($cost, ['job_id' => $this->scene->jobId, 'overhead' => true]);

    expect([$outcome->text, $outcome->isError])->toBe([CostCorrection::NOT_CHANGED.'Zakázka je buď vybraná, nebo režie.', true])
        ->and(($this->row)($cost))->toMatchArray(['job_id' => $job ? $this->scene->jobId : null, 'version' => 1])
        ->and(($this->corrected)())->toBe([]);
})->with(['u zakázky' => [true], 'u režie' => [false]]);

it('účtenku z fotky s jistou zakázkou přeřadí; přečtené údaje, fotka i nejasná částka zůstanou a věta ji připomene', function (array $unclear, string $reminder) {
    $cost = ($this->photoCost)($unclear);
    $before = ($this->row)($cost);

    $outcome = ($this->correct)($cost, ['job_id' => $this->scene->jobId, 'supplier' => 'Hornbach Brno']);
    $after = CompanyContext::run($this->scene->company->id, fn (): Cost => Cost::query()->findOrFail($cost));

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Náklad je opravený.')->toEndWith('}'.$reminder)
        ->and(($this->row)($cost))->toBe([...$before, 'job_id' => $this->scene->jobId, 'version' => 2])
        ->and($after->unclear_fields)->toBe($unclear)
        ->and(($this->corrected)())->toHaveCount(1);
})->with([
    'vše přečtené' => [[], ' Řekni řemeslníkovi, co teď u nákladu platí, ať případnou chybu uvidí.'],
    'nejasná částka' => [['total'], ' Řekni řemeslníkovi, co teď u nákladu platí, ať případnou chybu uvidí.'.sprintf(ReceiptOutcomeText::UNCLEAR, 'total')],
]);

it('přesun s popisem u účtenky z fotky odmítne celé volání a řekne, že zakázka projde bez popisu', function () {
    $cost = ($this->photoCost)([]);

    $outcome = ($this->correct)($cost, ['job_id' => $this->scene->jobId, 'description' => 'materiál na koupelnu']);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toStartWith('Nic se nezměnilo: u účtenky z fotky platí údaje z účtenky')->toEndWith(CostCorrection::JOB_WITHOUT_DESCRIPTION)
        ->and(($this->row)($cost))->toMatchArray(['job_id' => null, 'description' => null, 'version' => 1])
        ->and(($this->corrected)())->toBe([]);
});

it('účtenka s nejasnou částkou a stejnou jistou zakázkou z paměti zůstane v upřesnění a věta připomene nejasnou částku', function () {
    $cost = ($this->photoCost)(['total'], $this->scene->jobId);

    $outcome = ($this->correct)($cost, ['job_id' => strtoupper($this->scene->jobId)]);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Nic se nezměnilo: poslané údaje už na nákladu takhle jsou.')->toContain(sprintf(ReceiptOutcomeText::UNCLEAR, 'total'))
        ->and(($this->row)($cost))->toMatchArray(['job_id' => $this->scene->jobId, 'total' => null, 'version' => 1])
        ->and(($this->corrected)())->toBe([])
        ->and(CompanyActions::events($this->scene->company, 'cost.clarified'))->toBe([]);
});

it('jistě přečtený údaj účtenky z fotky neopraví, ani popis u účtenky s nejasnými údaji: platí účtenka', function (array $unclear, array $input) {
    $cost = ($this->photoCost)($unclear);

    $outcome = ($this->correct)($cost, $input);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toStartWith('Nic se nezměnilo: u účtenky z fotky platí údaje z účtenky')->toContain('"supplier":"Hornbach Brno"')
        ->and(($this->row)($cost))->toMatchArray(['description' => null, 'purchased_on' => '2026-11-20', 'version' => 1])
        ->and(($this->corrected)())->toBe([]);
})->with([
    'částka' => [[], ['total' => 1500]],
    'den nákupu' => [[], ['purchased_on' => '2026-11-21']],
    'částka se stejným dodavatelem z paměti' => [[], ['supplier' => ' Hornbach Brno ', 'currency' => 'czk', 'overhead' => true, 'total' => 1500]],
    'popis' => [[], ['description' => 'materiál na koupelnu']],
]);

it('účtenka s nejasnou zakázkou a popisem: zakázka se upřesní, popis se odmítne zvlášť; jen popis nic nezmění', function () {
    $cost = ($this->photoCost)(['job']);
    $other = ($this->photoCost)(['job', 'total']);

    $both = ($this->correct)($cost, ['job_id' => $this->scene->jobId, 'description' => 'materiál na koupelnu']);
    $alone = ($this->correct)($other, ['description' => 'materiál na koupelnu']);

    expect($both->isError)->toBeFalse()
        ->and($both->text)->toStartWith('Náklad je upřesněný.')->toContain(ClarifyCostTool::NO_DESCRIPTION)
        ->and(($this->row)($cost))->toMatchArray(['job_id' => $this->scene->jobId, 'description' => null])
        ->and([$alone->text, $alone->isError])->toBe([trim(ClarifyCostTool::NO_DESCRIPTION), true])
        ->and(($this->row)($other))->toMatchArray(['job_id' => null, 'description' => null, 'version' => 1])
        ->and(($this->corrected)())->toBe([]);
});

it('obnovené upřesnění vezme hotové upřesnění, i když náklad už nejasné údaje nemá', function () {
    $cost = ($this->photoCost)(['total']);
    $run = RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner);

    $first = ($this->correct)($cost, ['total' => 1234.5], fn () => $run);
    $again = ($this->correct)($cost, ['total' => 1234.5], fn () => $run);

    expect($first->text)->toStartWith('Náklad je upřesněný.')
        ->and($again->text)->toBe($first->text)
        ->and(($this->row)($cost))->toMatchArray(['total' => 123450, 'version' => 2])
        ->and(($this->corrected)())->toBe([]);
});

it('náklad z věty s doloženou fotkou jde opravit; od účtenky se pak liší', function () {
    $cost = $this->turns->spoken(200000);
    $file = $this->turns->png('doklad-k-ceste');
    CompanyActions::run($this->scene->company, new AttachCostReceipt($cost, $file, 210000, 'CZK', 200000, 'CZK'), actor: $this->scene->tradesman());

    $outcome = ($this->correct)($cost, ['total' => 2500]);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Náklad je opravený.')->toContain('"total":"2 500 Kč"')
        ->and($this->turns->costs())->toBe([['file_id' => $file, 'job_id' => $this->scene->jobId, 'total' => 250000, 'origin' => 'spoken']]);
});

it('obnovený tah vezme hotovou opravu a podruhé nic nezapíše', function () {
    $cost = $this->turns->spoken(200000);
    $run = RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner);

    $first = ($this->correct)($cost, ['total' => 2500], fn () => $run);
    $again = ($this->correct)($cost, ['total' => 2500], fn () => $run);

    expect($again->text)->toBe($first->text)
        ->and($again->isError)->toBeFalse()
        ->and(($this->row)($cost))->toMatchArray(['total' => 250000, 'version' => 2])
        ->and(($this->corrected)())->toHaveCount(1);
});

it('neznámý nebo zrušený náklad je chyba nástroje s radou, kde cost_id najít', function () {
    $cost = $this->turns->spoken(200000);
    CompanyActions::run($this->scene->company, new CancelCost($cost), actor: $this->scene->tradesman());
    $unknown = (string) Str::uuid7();
    BlindFake::knows($unknown, 'test chyby: id, které ve firmě není');

    expect([($this->correct)($cost, ['total' => 2500])->text, ($this->correct)($unknown, ['total' => 2500])->text])->toBe([ClarifyCostTool::NOT_FOUND, ClarifyCostTool::NOT_FOUND])
        ->and(ClarifyCostTool::NOT_FOUND)->toContain(RecordCostTool::NAME, 'list_records')
        ->and(($this->row)($cost))->toMatchArray(['total' => 200000]);
});

it('náklad změněný mezi načtením a opravou: pravdivá věta o souběhu, ne technický důvod, a nic se nezmění', function () {
    $cost = $this->turns->spoken(200000);
    $stale = CompanyContext::run($this->scene->company->id, fn (): Cost => Cost::query()->findOrFail($cost));
    ($this->correct)($cost, ['description' => 'cesta do Brna']);

    $outcome = app(CostCorrection::class)->run(['total' => 2500], 250000, null, RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner), $stale);

    expect([$outcome->text, $outcome->isError])->toBe([CostCorrection::CONFLICT, true])
        ->and(($this->row)($cost))->toMatchArray(['total' => 200000, 'description' => 'cesta do Brna', 'version' => 2]);
});

it('„doklad nemám“ s nejasným datem: datum se upřesní a o volbě výsledek řekne, že se nezapsala; sama dostane důvod (#1550)', function () {
    $cost = ($this->photoCost)(['purchased_on'], $this->scene->jobId);
    $marked = fn (): bool => CompanyContext::run($this->scene->company->id, fn () => (bool) DB::table('costs')->where('id', $cost)->value('no_receipt'));

    $alone = ($this->correct)($cost, ['no_receipt' => true]);
    $together = ($this->correct)($cost, ['purchased_on' => '2026-11-19', 'no_receipt' => true]);

    expect([$alone->text, $alone->isError])->toBe([CostCorrection::NOT_CHANGED.'U tohohle nákladu doklad už je.', true])
        ->and($together->isError)->toBeFalse($together->text)
        ->and($together->text)->toContain(ClarifyCostTool::NO_RECEIPT_CHOICE)->not->toContain(ClarifyCostTool::NO_BILLING)
        ->and(($this->row)($cost)['purchased_on'])->toBe('2026-11-19')
        ->and($marked())->toBeFalse();
});

it('náklad cizí firmy nástroj nenajde a nic na něm nezmění', function () {
    $foreign = Appointments::scene(phone: '602999888');
    $recorded = CompanyActions::run($foreign->company, new RecordCost(
        CostOrigin::Spoken, null, $foreign->jobId, null, null, 200000, 'CZK', null, [], 'cesta cizí firmy',
    ), actor: $foreign->tradesman());
    $cost = CompanyActions::string($recorded->data['cost_id'] ?? null, 'Náklad cizí firmy se nezapsal.');
    BlindFake::knows($cost, 'test chyby: náklad jiné firmy, model ho nemá odkud znát');

    $outcome = ($this->correct)($cost, ['total' => 2500]);
    $row = (array) CompanyContext::run($foreign->company->id, fn () => DB::table('costs')->where('id', $cost)->first(['total', 'version']));

    expect([$outcome->text, $outcome->isError])->toBe([ClarifyCostTool::NOT_FOUND, true])
        ->and($row)->toBe(['total' => 200000, 'version' => 1]);
});

it('popis nástroje: když slovům řemeslníka sedí víc nákladů, nic neopraví a zeptá se (živá zkouška #2134, stejná věta jako u termínů)', function () {
    expect(app(ClarifyCostTool::class)->definition()->description)->toContain('když jeho slovům sedí víc nákladů, nevolej to a zeptej se, který myslí');
});
