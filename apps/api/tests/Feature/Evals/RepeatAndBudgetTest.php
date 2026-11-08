<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\File;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\TestDirectories;

/*
 * Opakování, pass^k a rozpočet eval sady přes `evals:run` s fake modelem (případy druhu
 * `reply`, jedno volání na běh). Haiku 5.5: 1000 vstupních + 200 výstupních tokenů = 200 µUSD.
 */

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    $this->cases = TestDirectories::unique('eval-cases');
    config(['ai.model' => 'claude-haiku-5-5']);
    File::ensureDirectoryExists($this->cases);
    File::put($this->cases.'/a.yaml', "kind: reply\nid: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contains: [ahoj]\n");
});

afterEach(function () {
    File::deleteDirectory($this->reports);
    File::deleteDirectory($this->cases);
});

function costlyReply(string $text): Reply
{
    return Reply::withText($text, new Usage(inputTokens: 1000, outputTokens: 200));
}

it('opakuje každý případ k-krát a pass^k má jen případ, který prošel všechny běhy', function () {
    File::put($this->cases.'/b.yaml', "kind: reply\nid: b\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contains: [ahoj]\n");
    // Po kolech: a, b, a, b, a, b; b jednou selže.
    FakeModel::swap(array_map(fn (string $text) => costlyReply($text), ['Ahoj', 'Ahoj', 'Ahoj', 'Nazdar', 'Ahoj', 'Ahoj']));

    $this->artisan('evals:run', ['--path' => $this->cases, '--repeat' => '3'])
        ->expectsOutputToContain('pass^3: 1 z 2 případů')
        ->assertExitCode(1);

    $report = EvalRuns::report($this->reports);
    expect($report['summary'])->toBe([
        'cases' => 2, 'k' => 3, 'cases_pass_k' => 1, 'pass_k' => 0.5,
        'runs' => 6, 'passed_runs' => 5, 'pass_1' => 0.833, 'cost_microusd' => 1200,
        'awaiting_judge' => 0, 'not_judged' => 0,
    ])
        ->and(array_map(fn (array $case) => [$case['id'], $case['runs'], $case['passed_runs'], $case['pass_rate'], $case['pass_k'], $case['cost_microusd']], $report['cases']))
        ->toEqual([['a', 3, 3, 1, true, 600], ['b', 3, 2, 0.667, false, 600]])
        ->and($report['cases'][1]['results'][1]['failures'])->toBe(['text neobsahuje „ahoj“']);
});

it('všechny běhy všech případů prošly: sada prošla a souhrn v Markdownu ukáže pass^k a cenu', function () {
    $markdown = $this->cases.'/summary.md';
    FakeModel::swap([costlyReply('Ahoj'), costlyReply('Ahoj')]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--repeat' => '2', '--markdown' => $markdown])->assertSuccessful();

    expect(File::get($markdown))->toContain('**pass^2: 1 z 1 případů** · pass@1 100 % · utraceno 0.000400 USD')
        ->toContain('| a | ano | 2/2 | 0.000400 |  |');
});

it('rozpočet zastaví sadu dřív, než by ho další běh mohl přesáhnout; nedoběhlý případ nemá pass^k', function () {
    $fake = FakeModel::swap([costlyReply('Ahoj'), costlyReply('Ahoj'), costlyReply('Ahoj')]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--repeat' => '3', '--max-cost' => '0.0005'])
        ->expectsOutputToContain('Sada skončila dřív')
        ->assertExitCode(1);

    $report = EvalRuns::report($this->reports);
    expect($fake->remaining())->toBe(1)
        ->and($report['cases'][0])->toMatchArray(['runs' => 2, 'pass_k' => null])
        ->and($report['summary']['cost_microusd'])->toBe(400)
        ->and($report['spent_microusd'])->toBe(400)
        ->and($report['max_cost_microusd'])->toBe(500)
        ->and($report['stopped'])->toContain('0.000400 USD');
});

it('kandidát s ceníkem projde více voláními v eval sadě s rozpočtem', function (string $model, int $cost) {
    config(['ai.model' => $model]);
    $fake = FakeModel::swap([costlyReply('Ahoj'), costlyReply('Ahoj')]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--repeat' => '2', '--max-cost' => '0.0008'])->assertSuccessful();

    $report = EvalRuns::report($this->reports);
    expect($fake->remaining())->toBe(0)
        ->and($report['summary']['cost_microusd'])->toBe($cost)
        ->and($report['spent_microusd'])->toBe($cost)
        ->and($report['stopped'])->toBeNull();
})->with([
    'Mistral EU' => ['mistral-small-2603', 594],
    'Azure Data Zone EU' => ['gpt-6-luna', 480],
]);

it('model bez ceníku rozpočet hlídat nedovolí: po prvním volání sada skončí', function () {
    config(['ai.model' => 'neznamy-model']);
    $fake = FakeModel::swap([costlyReply('Ahoj'), costlyReply('Ahoj')]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--repeat' => '2', '--max-cost' => '1'])->assertExitCode(1);

    expect($fake->remaining())->toBe(1)
        ->and(EvalRuns::report($this->reports)['stopped'])->toContain('nemá v `ai.prices` ceník');
});

it('odmítne neplatné opakování a rozpočet dřív, než zavolá model', function (array $options, string $message) {
    $fake = FakeModel::swap([costlyReply('Ahoj')]);

    $this->artisan('evals:run', ['--path' => $this->cases, ...$options])->expectsOutputToContain($message)->assertExitCode(1);

    expect($fake->remaining())->toBe(1);
})->with([
    'opakování nula' => [['--repeat' => '0'], '`--repeat` má být kladné celé číslo'],
    'rozpočet slovy' => [['--max-cost' => 'deset'], '`--max-cost` má být kladná částka'],
    'rozpočet nula' => [['--max-cost' => '0'], '`--max-cost` má být kladná částka'],
]);

it('neznámý druh případu a překlep v kontrole odmítne s cestou k souboru', function (string $yaml, string $message) {
    File::put($this->cases.'/a.yaml', $yaml);
    FakeModel::swap([]);

    $this->artisan('evals:run', ['--path' => $this->cases])->expectsOutputToContain($message)->assertExitCode(1);
})->with([
    'bez druhu' => ["id: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect: {}\n", 'a.yaml: `kind` má být neprázdný řetězec'],
    'neznámý druh' => ["kind: chat\nid: a\n", 'Neznámý `kind` „chat“'],
    'překlep v expect' => ["kind: reply\nid: a\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contain: [x]\n", '`expect` má neznámé klíče: text_contain'],
]);
