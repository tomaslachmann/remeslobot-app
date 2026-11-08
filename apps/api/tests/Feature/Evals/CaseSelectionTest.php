<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\File;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\TestDirectories;

/*
 * Výběr případů přes `evals:run --case` s fake modelem (ruční běh `evals.yml` se vstupem `cases`).
 * Tři případy druhu `reply`, jedno volání na běh. Haiku 5.5: 1000 vstupních + 200 výstupních
 * tokenů = 200 µUSD za běh.
 */

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    $this->cases = TestDirectories::unique('eval-cases');
    config(['ai.model' => 'claude-haiku-5-5']);
    File::ensureDirectoryExists($this->cases);
    foreach (['a', 'b', 'c'] as $id) {
        File::put("{$this->cases}/{$id}.yaml", "kind: reply\nid: {$id}\nsystem: ''\nmessages:\n  - {role: user, content: Ahoj}\nexpect:\n  text_contains: [ahoj]\n");
    }
    $reply = Reply::withText('Ahoj', new Usage(inputTokens: 1000, outputTokens: 200));
    $this->model = FakeModel::swap([$reply, $reply, $reply]);
});

afterEach(function () {
    File::deleteDirectory($this->reports);
    File::deleteDirectory($this->cases);
});

/**
 * Id případů v reportu.
 *
 * @param  array<string, mixed>  $report
 * @return list<string>
 */
function reportedCases(array $report): array
{
    return array_column($report['cases'], 'id');
}

it('vybraný případ běží sám a útrata v reportu odpovídá jen jemu', function () {
    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['b']])->assertSuccessful();

    $report = EvalRuns::report($this->reports);
    expect($this->model->remaining())->toBe(2)
        ->and(reportedCases($report))->toBe(['b'])
        ->and($report['summary'])->toMatchArray(['cases' => 1, 'runs' => 1, 'cost_microusd' => 200])
        ->and($report['spent_microusd'])->toBe(200)
        ->and(array_column(EvalRuns::calls($this->reports)['runs'], 'case'))->toBe(['b']);
});

it('jedna hodnota nese víc případů oddělených čárkou, tak jak ji předá vstup workflow', function (string $value) {
    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => [$value]])->assertSuccessful();

    $report = EvalRuns::report($this->reports);
    expect($this->model->remaining())->toBe(1)
        ->and(reportedCases($report))->toBe(['a', 'c'])
        ->and($report['spent_microusd'])->toBe(400);
})->with([
    'bez mezer' => ['a,c'],
    's mezerami' => [' a , c '],
]);

it('případ vybraný dvakrát běží a platí se jednou', function () {
    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['a,a']])->assertSuccessful();

    $report = EvalRuns::report($this->reports);
    expect($this->model->remaining())->toBe(2)
        ->and(reportedCases($report))->toBe(['a'])
        ->and($report['spent_microusd'])->toBe(200);
});

it('bez výběru běží všechny případy', function () {
    $this->artisan('evals:run', ['--path' => $this->cases])->assertSuccessful();

    $report = EvalRuns::report($this->reports);
    expect($this->model->remaining())->toBe(0)
        ->and(reportedCases($report))->toBe(['a', 'b', 'c'])
        ->and($report['spent_microusd'])->toBe(600);
});

it('neznámý případ odmítne dřív, než zavolá model, i vedle známého', function (string $value) {
    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => [$value]])
        ->expectsOutputToContain('Neznámé případy: neni-tu')
        ->assertExitCode(1);

    expect($this->model->remaining())->toBe(3)
        ->and(File::exists($this->reports))->toBeFalse();
})->with([
    'sám' => ['neni-tu'],
    'vedle známého' => ['a,neni-tu'],
]);

// Překlep ve výběru nesmí pustit celou placenou sadu; všechny případy znamená výběr úplně vynechat.
it('prázdné id ve výběru odmítne dřív, než zavolá model', function (?string $value) {
    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => [$value]])
        ->expectsOutputToContain('`--case` obsahuje prázdné id')
        ->assertExitCode(1);

    expect($this->model->remaining())->toBe(3)
        ->and(File::exists($this->reports))->toBeFalse();
})->with([
    'volba bez hodnoty' => [null],
    'prázdná hodnota' => [''],
    'jen mezera' => [' '],
    'jen čárka' => [','],
    'čárka na konci' => ['a,'],
]);
