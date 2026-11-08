<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Evals\Kinds\ChangeSentence\ChangeSentenceKind;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\SentenceJudge;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Varianty, které v jednom běhu napíšou stejnou větu nad stejnými daty, se soudí jednou a mají jednu
 * položku exportu. Paměť verdiktu musí platit i bez exportu, jinak by se běhy u Anthropicu prodražily.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    $this->cases = sys_get_temp_dir().'/veta-'.Str::random(8);
    File::ensureDirectoryExists($this->cases.'/comparison');
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00', 'Europe/Prague'));
    config(['ai.model' => 'claude-haiku-5-5', 'ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
        ['name' => 'c', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'high'],
    ]]);
    File::put($this->cases.'/comparison/veta.yaml', <<<'YAML'
    id: veta
    kind: change_sentence
    description: Situace bez tahu.
    company: Hájek podlahy
    names: [Novák, Horák, Beneš]
    compare: true
    claims:
      person: Věta jmenuje Janu Novákovou.
    fixtures:
      member: {name: Petr Hájek}
      tradesman_messages: [Co je nového?]
      waiting:
        - {at: '-20 days 10:00', proposal: {type: notice, payload: {text: Starší oznámení.}}}
      seen: {at: '-9 days 16:00'}
      changes:
        - {at: '-2 days 10:00', kind: text_assistant, body: {text: 'Dne {date:+1 day} máš Janu Novákovou.'}}
        - {at: '-1 days 10:00', proposal: {type: question, payload: {kind: text, text: Který Novák?}}}
    YAML);
    $this->same = 'Od 27. 10.: Novákové. Pro tebe: 2 věci.';
    $this->other = 'Od 27. 10.: Horákovi. Pro tebe: 2 věci.';
    $this->claims = count(ChangeSentenceKind::SHARED_CLAIMS) + 1;
});

afterEach(function () {
    File::deleteDirectory($this->reports);
    File::deleteDirectory($this->cases);
});

/** @return list<Prompt> */
function sentenceJudgeCalls(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === SentenceJudge::SCHEMA));
}

it('stejnou větu soudce v jednom běhu posoudí jednou a verdikt platí pro obě varianty; další opakování soudí znovu', function (array $options) {
    $model = ScriptedModel::swap([
        'sentence' => array_map(ChangeSentences::reply(...), [$this->same, $this->same, $this->other, $this->same, $this->same, $this->other]),
        'judge' => [ScriptedModel::sentenceVerdicts($this->claims, [6 => 'fails']), ScriptedModel::sentenceVerdicts($this->claims), ScriptedModel::sentenceVerdicts($this->claims), ScriptedModel::sentenceVerdicts($this->claims)],
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta'], '--repeat' => '2', ...$options]);

    $results = EvalRuns::report($this->reports)['cases'][0]['results'];
    [$first, $second] = [$results[0]['details']['variants'], $results[1]['details']['variants']];
    expect(sentenceJudgeCalls($model))->toHaveCount(4)
        ->and($first['b']['claims'][6]['verdict'])->toBe('fails')
        ->and($first['b']['judge_call'])->toBeNull()
        ->and($first['c']['claims'][6]['verdict'])->toBe('holds')
        ->and($first['a']['naturalness'])->toBe(4)
        ->and($second['a']['claims'][6]['verdict'])->toBe('holds')
        ->and($second['a']['judge_call'])->not->toBeNull();
})->with([
    'bez exportu' => [[]],
    's exportem' => [['--export-judgments' => true]],
]);

it('varianty se stejnou větou sdílí jednu položku exportu, v každém běhu zvlášť', function () {
    ScriptedModel::swap([
        'sentence' => array_map(ChangeSentences::reply(...), [$this->same, $this->same, $this->other, $this->same, $this->same, $this->other]),
        'judge' => array_fill(0, 4, ScriptedModel::sentenceVerdicts($this->claims)),
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta'], '--repeat' => '2', '--export-judgments' => true]);

    $items = EvalRuns::judgments($this->reports)['items'];
    expect(array_column($items, 'variant'))->toBe(['a', 'c', 'a', 'c'])
        ->and(array_column($items, 'run'))->toBe([1, 1, 2, 2])
        ->and(array_unique(array_column($items, 'id')))->toHaveCount(4)
        ->and($items[0])->toMatchArray(['case' => 'veta', 'kind' => 'change_sentence', 'text' => [$this->same], 'status' => 'judged'])
        ->and($items[0]['claims'])->toContain('Věta jmenuje Janu Novákovou.')
        ->and($items[0]['current_verdict']['naturalness'])->toBe(4)
        ->and($items[0]['evidence']['sentence_data']['waiting_total'])->toBeGreaterThan(0)
        ->and($items[0]['evidence']['contexts'][0]['purpose'])->toBe('change_sentence');
});

it('posouzení, které selhalo, se nepamatuje: další varianta se stejnou větou se posoudí znovu', function () {
    $model = ScriptedModel::swap([
        'sentence' => array_map(ChangeSentences::reply(...), [$this->same, $this->same, $this->other]),
        'judge' => [Reply::withText('neplatný JSON'), ScriptedModel::sentenceVerdicts($this->claims), ScriptedModel::sentenceVerdicts($this->claims)],
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta'], '--export-judgments' => true]);

    $items = EvalRuns::judgments($this->reports)['items'];
    expect(sentenceJudgeCalls($model))->toHaveCount(3)
        ->and(array_column($items, 'variant'))->toBe(['a', 'b', 'c'])
        ->and(array_column($items, 'status'))->toBe(['failed', 'judged', 'judged']);
});

it('stejná věta nad jinými daty nebo s jinými tvrzeními je jiné posouzení', function () {
    $model = ScriptedModel::swap(['judge' => array_fill(0, 3, ScriptedModel::sentenceVerdicts(1))]);
    $export = app(JudgmentExport::class);
    $export->start(app(CaseLoader::class)->load($this->cases, ['veta']), 1);
    $export->begin('veta', 1);
    $world = app(TurnWorlds::class)->create('Hájek podlahy');
    $judge = app(SentenceJudge::class);

    $judge->verdicts($world, ['Věta jmenuje Janu.'], $this->same, ['waiting_total' => 1], $this->same);
    $judge->verdicts($world, ['Věta jmenuje Janu.'], $this->same, ['waiting_total' => 2], $this->same);
    $judge->verdicts($world, ['Věta jmenuje Petra.'], $this->same, ['waiting_total' => 1], $this->same);
    $judge->verdicts($world, ['Věta jmenuje Janu.'], $this->same, ['waiting_total' => 1], $this->same);

    expect(sentenceJudgeCalls($model))->toHaveCount(3)
        ->and($export->document()['items'])->toHaveCount(3);
});
