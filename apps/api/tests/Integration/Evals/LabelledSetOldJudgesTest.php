<?php

use App\Domain\Ai\FakeModel;
use Illuminate\Support\Facades\File;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;
use Tests\Support\Evals\TestDirectories;

// Běh B (#568): staří soudci nad označenou sadou. TODO(#569): smaže se s `--labelled-set`.

uses(CleanDatabase::class);

beforeEach(function () {
    config(['ai.model' => 'claude-haiku-5-5']);
    $this->reports = EvalRuns::prepare();
    $this->sets = TestDirectories::unique('labelled-set');
    File::ensureDirectoryExists($this->sets);
    $this->conversation = [
        ['from' => 'tradesman', 'channel' => 'app', 'body' => 'Kdy jsem byl u Novákové?'],
        ['from' => 'assistant', 'channel' => 'app', 'body' => 'U Jany Novákové jsi byl 3. 11.'],
    ];
    $this->sentenceData = ['today' => '2026-11-05', 'changes_total' => 1, 'changes' => [['author' => 'assistant', 'text' => 'Jiří Beneš zaplatil zálohu.']], 'waiting' => []];
    $this->items = [
        ['id' => 'aa11', 'case' => 'remeslnik-navstevy', 'kind' => 'conversation', 'claims' => ['Asistent se zeptal, kterou Novákovou myslí.'], 'text' => ['U Jany Novákové jsi byl 3. 11.'], 'context' => ['conversation' => $this->conversation], 'human_label' => 'fails', 'human_note' => null],
        ['id' => 'bb22', 'case' => 'veta-zaloha', 'kind' => 'change_sentence', 'claims' => ['Věta nic nepřidává.'], 'text' => ['Jiří Beneš zaplatil zálohu.'], 'context' => $this->sentenceData, 'human_label' => 'holds', 'human_note' => null],
    ];
    $this->write = function (array $items): string {
        $path = $this->sets.'/set.json';
        File::put($path, json_encode(['format_version' => 1, 'description' => 'test', 'items' => $items], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $path;
    };
});

afterEach(function () {
    File::deleteDirectory($this->sets);
    File::deleteDirectory($this->reports);
});

/** @return array<string, mixed> */
function firstMessageJson(array $call): array
{
    return json_decode($call['request']['messages'][0]['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
}

it('posoudí každou položku sady jejím starým soudcem nad přesně jejími daty, bez tahu', function () {
    ScriptedModel::swap(['judge' => [ScriptedModel::verdict('holds', 'Zeptal se.'), ScriptedModel::sentenceVerdicts(1)]]);

    $this->artisan('evals:run', ['--labelled-set' => ($this->write)($this->items), '--export-judgments' => true])->assertFailed();

    $runs = EvalRuns::calls($this->reports)['runs'];
    expect(array_column($runs, 'case'))->toBe(['aa11', 'bb22'])
        ->and(array_map(fn (array $run) => count($run['model_calls']), $runs))->toBe([1, 1]);
    $conversation = $runs[0]['model_calls'][0];
    $sentence = $runs[1]['model_calls'][0];
    expect(firstMessageJson($conversation))->toBe(['claim' => 'Asistent se zeptal, kterou Novákovou myslí.', 'conversation' => $this->conversation])
        ->and($conversation['request']['output_schema']['name'])->toBe('judge_verdict')
        ->and($conversation['model'])->toBe('claude-haiku-5-5')
        ->and(json_decode($sentence['request']['stable_prefix'][1]['text'], true))->toBe(['claims' => [['claim' => 0, 'text' => 'Věta nic nepřidává.']], 'sentence_data' => $this->sentenceData])
        ->and($sentence['request']['messages'][0]['content'][0]['text'])->toBe('Věta: "Jiří Beneš zaplatil zálohu."')
        ->and($sentence['model'])->toBe(config('ai.evals.change_sentence_judge.model'));

    $cases = array_column(EvalRuns::report($this->reports)['cases'], null, 'id');
    expect($cases['aa11']['results'][0]['failures'])->toBe(['false-pass: soudce tvrzení pustil, člověk ho označil fails'])
        ->and($cases['bb22']['results'][0]['passed'])->toBeTrue();

    $judged = array_column(EvalRuns::judgments($this->reports)['items'], 'current_verdict', 'case');
    expect($judged['aa11'])->toBe(['verdict' => 'holds', 'reason' => 'Zeptal se.'])
        ->and($judged['bb22']['claims'])->toBe([['claim' => 'Věta nic nepřidává.', 'verdict' => 'holds', 'reason' => '']]);
});

it('hlásí falešně odmítnutou položku s důvodem soudce', function () {
    ScriptedModel::swap(['judge' => [ScriptedModel::sentenceVerdicts(1, [0 => 'fails'])]]);

    $this->artisan('evals:run', ['--labelled-set' => ($this->write)([$this->items[1]])])->assertFailed();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])
        ->toBe(['falešně odmítnuto: soudce věty: „Věta nic nepřidává.“ fails (Podle dat.)']);
});

it('odmítne vadnou sadu dřív, než zavolá model', function (Closure $change, string $message) {
    FakeModel::swap([]);
    $items = $this->items;
    $change($items);

    $this->artisan('evals:run', ['--labelled-set' => ($this->write)($items)])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(glob($this->reports.'/*.json') ?: [])->toBe([]);
})->with([
    'dvě tvrzení' => [function (array &$items) {
        $items[0]['claims'][] = 'Druhé tvrzení.';
    }, 'položka aa11: `claims` má mít právě jednu hodnotu'],
    'neznámý druh' => [function (array &$items) {
        $items[0]['kind'] = 'reply';
    }, 'Starý soudce pro druh „reply“ není'],
    'rozhovor bez přepisu' => [function (array &$items) {
        $items[0]['context'] = ['seen_at' => 'včera'];
    }, 'položka aa11: `context.conversation` má být neprázdný seznam'],
    'značka mimo holds a fails' => [function (array &$items) {
        $items[1]['human_label'] = 'unsure';
    }, 'položka bb22: `human_label` má být holds nebo fails'],
    'stejné id' => [function (array &$items) {
        $items[1]['id'] = 'aa11';
    }, 'dvě položky mají stejné id'],
]);

it('nepustí sadu s výběrem případů, jinou složkou ani víc opakováními', function (array $options) {
    FakeModel::swap([]);

    $this->artisan('evals:run', ['--labelled-set' => ($this->write)($this->items), ...$options])
        ->expectsOutputToContain('`--case`, `--path` ani `--repeat` jiné než 1 s ním nejdou')
        ->assertFailed();

    expect(glob($this->reports.'/*.json') ?: [])->toBe([]);
})->with([
    'case' => [['--case' => ['aa11']]],
    'path' => [['--path' => '/tmp']],
    'repeat 3' => [['--repeat' => '3']],
]);
