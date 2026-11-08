<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\TestDirectories;

/*
 * Export volání modelu vedle eval reportu (#411): databáze evalu po běhu v CI zmizí, takže
 * u neúspěšného případu musí jít zpětně zjistit, co model dostal a co vrátil. Případy druhu
 * `reply` s fake modelem, jedno volání na běh. Haiku 5.5: 1000 + 200 tokenů = 200 µUSD.
 */

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    $this->cases = TestDirectories::unique('eval-cases');
    config(['ai.model' => 'claude-haiku-5-5']);
    File::ensureDirectoryExists($this->cases);
    foreach (['a' => 'Pozdrav A', 'b' => 'Pozdrav B'] as $id => $question) {
        File::put("{$this->cases}/{$id}.yaml", "kind: reply\nid: {$id}\nsystem: Jsi Bára.\nmessages:\n  - {role: user, content: {$question}}\nexpect:\n  text_contains: [ahoj]\n");
    }
});

afterEach(function () {
    File::deleteDirectory($this->reports);
    File::deleteDirectory($this->cases);
});

function exportReply(string $text): Reply
{
    return Reply::withText($text, new Usage(inputTokens: 1000, outputTokens: 200));
}

/**
 * Běh `$run` případu `$case` v exportu.
 *
 * @param  array<string, mixed>  $calls
 * @return array<string, mixed>
 */
function exportedRun(array $calls, string $case, int $run): array
{
    $found = array_values(array_filter($calls['runs'], fn (array $entry) => $entry['case'] === $case && $entry['run'] === $run));
    expect($found)->toHaveCount(1);

    return $found[0];
}

it('uloží vedle reportu volání každého běhu i neúspěšného případu a report na ně odkazuje', function () {
    // Po kolech: a, b, a, b; b ve druhém kole neprojde.
    FakeModel::swap([exportReply('Ahoj A1'), exportReply('Ahoj B1'), exportReply('Ahoj A2'), exportReply('Nazdar B2')]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--repeat' => '2'])->assertExitCode(1);

    $report = EvalRuns::report($this->reports);
    $calls = EvalRuns::calls($this->reports);
    $failed = $report['cases'][1]['results'][1];
    $exported = exportedRun($calls, 'b', 2);
    $call = $exported['model_calls'][0];

    expect($report['model_calls_file'])->toEndWith('.model-calls.json')
        ->and($calls['report'])->toBe(str_replace('.model-calls.json', '.json', $report['model_calls_file']))
        ->and(array_map(fn (array $run) => [$run['case'], $run['run'], $run['counted'], count($run['model_calls'])], $calls['runs']))
        ->toBe([['a', 1, true, 1], ['b', 1, true, 1], ['a', 2, true, 1], ['b', 2, true, 1]])
        ->and($failed)->toMatchArray(['run' => 2, 'passed' => false])
        ->and($failed['model_call_ids'])->toHaveCount(1)->each->toBeString()
        ->and($call['id'])->toBe($failed['model_call_ids'][0])
        ->and($call)->toMatchArray([
            'purpose' => Prompt::PURPOSE_EVAL, 'model' => 'claude-haiku-5-5', 'status' => 'ok', 'stop_reason' => 'end_turn',
            'input_tokens' => 1000, 'output_tokens' => 200, 'cost_microusd' => 200, 'usage_state' => 'complete',
        ])
        ->and($call['request'])->toMatchArray(['system' => 'Jsi Bára.', 'purpose' => Prompt::PURPOSE_EVAL])
        ->and($call['request']['messages'][0]['content'][0]['text'])->toBe('Pozdrav B')
        ->and($call['response']['content'][0]['text'])->toBe('Nazdar B2')
        ->and($report['interrupted'])->toBeNull();
});

it('uloží volání i sady, kterou zastavil rozpočet', function () {
    FakeModel::swap([exportReply('Ahoj'), exportReply('Ahoj'), exportReply('Ahoj')]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--repeat' => '2', '--max-cost' => '0.0005'])
        ->expectsOutputToContain('Sada skončila dřív')
        ->assertExitCode(1);

    $report = EvalRuns::report($this->reports);
    expect(array_map(fn (array $run) => [$run['case'], $run['run'], $run['model_calls'][0]['response']['content'][0]['text']], EvalRuns::calls($this->reports)['runs']))
        ->toBe([['a', 1, 'Ahoj'], ['b', 1, 'Ahoj']])
        ->and($report['stopped'])->not->toBeNull()
        // Rozpočet zastavil sadu před dalším během: přerušený běh žádné volání nemá.
        ->and($report['interrupted'])->toBeNull();
});

it('spadlé volání: v reportu, exportu, na konzoli ani v souhrnu nejsou klíče ani hlavičky autorizace', function () {
    config(['ai.anthropic.api_key' => 'sk-ant-tajny-klic-411']);
    $leak = 'HTTP 401: klíč sk-ant-tajny-klic-411 neplatí; Authorization: Bearer docasny-token-411; hlavičky {"Authorization": ["Bearer pole-token-411"]}';
    $masked = 'HTTP 401: klíč [skryto] neplatí; Authorization: Bearer [skryto]; hlavičky {"Authorization": ["Bearer [skryto]"]}';
    FakeModel::swap([fn () => throw ModelFailed::because($leak), exportReply('Ahoj')]);
    $markdown = $this->reports.'-summary.md';

    $status = Artisan::call('evals:run', ['--path' => $this->cases, '--markdown' => $markdown]);
    $console = Artisan::output();
    $summary = File::get($markdown);
    File::delete($markdown);

    $written = implode("\n", array_map(File::get(...), glob($this->reports.'/*.json') ?: []));
    $call = exportedRun(EvalRuns::calls($this->reports), 'a', 1)['model_calls'][0];
    $failed = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($status)->toBe(1)
        ->and(glob($this->reports.'/*.json'))->toHaveCount(3);
    foreach (['sk-ant-tajny-klic-411', 'docasny-token-411', 'pole-token-411'] as $secret) {
        expect($written)->not->toContain($secret)
            ->and($console)->not->toContain($secret)
            ->and($summary)->not->toContain($secret);
    }
    expect($call)->toMatchArray(['status' => 'failed', 'response' => null, 'error' => $masked])
        ->and($failed['model_call_ids'])->toBe([$call['id']])
        ->and($failed['failures'][0])->toContain($masked)
        ->and($console)->toContain('klíč [skryto] neplatí')
        ->and($summary)->toContain('klíč [skryto] neplatí');
});
