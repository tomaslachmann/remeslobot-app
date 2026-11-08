<?php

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
 * Varianty, které v jednom běhu napíšou stejnou větu nad stejnými daty, mají jednu položku exportu
 * a soudce ji posoudí jednou; každá varianta na ni čeká pod stejným id.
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

it('stejná věta má v běhu jednu položku a každá varianta na ni čeká; další opakování má vlastní', function () {
    $model = ScriptedModel::swap([
        'sentence' => array_map(ChangeSentences::reply(...), [$this->same, $this->same, $this->other, $this->same, $this->same, $this->other]),
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta'], '--repeat' => '2'])->assertExitCode(3);

    $items = EvalRuns::judgments($this->reports)['items'];
    $case = EvalRuns::report($this->reports)['cases'][0];
    $judgments = array_column($case['results'], 'judgments');
    expect($model->prompts())->toHaveCount(6)
        ->and(array_column($items, 'variant'))->toBe(['a', 'c', 'a', 'c'])
        ->and(array_column($items, 'run'))->toBe([1, 1, 2, 2])
        ->and(array_unique(array_column($items, 'id')))->toHaveCount(4)
        ->and(array_column($judgments[0], 'variant'))->toBe(['a', 'b', 'c'])
        ->and(array_column($judgments[0], 'id'))->toBe([$items[0]['id'], $items[0]['id'], $items[1]['id']])
        ->and(array_column($judgments[1], 'id'))->toBe([$items[2]['id'], $items[2]['id'], $items[3]['id']])
        ->and($judgments[0][1]['claims'])->toBe($this->claims)
        ->and($case['awaiting_judge'])->toBe(4)
        ->and($items[0])->toMatchArray(['case' => 'veta', 'kind' => 'change_sentence', 'text' => [$this->same], 'status' => 'judged'])
        ->and($items[0]['claims'])->toContain('Věta jmenuje Janu Novákovou.')
        ->and($items[0]['evidence']['sentence_data']['waiting_total'])->toBeGreaterThan(0)
        ->and($items[0]['evidence']['contexts'][0]['purpose'])->toBe('change_sentence');
});

it('položka pro soudce mimo běh je chyba, i když stejná věta v předchozím běhu už položku měla', function () {
    $export = app(JudgmentExport::class);
    $submit = fn () => $export->submit('change_sentence', 'firma', ['Tvrzení.'], [$this->same], ['waiting_total' => 1], sameAs: 'klic');

    expect($submit)->toThrow(LogicException::class, 'mimo běh');

    $export->start(app(CaseLoader::class)->load($this->cases, ['veta']), 1);
    $export->begin('veta', 1);
    $submit();
    $export->finish('completed');

    expect($submit)->toThrow(LogicException::class, 'mimo běh');
});

it('stejná věta nad jinými daty nebo s jinými tvrzeními je jiné posouzení', function () {
    $export = app(JudgmentExport::class);
    $export->start(app(CaseLoader::class)->load($this->cases, ['veta']), 1);
    $export->begin('veta', 1);
    $world = app(TurnWorlds::class)->create('Hájek podlahy');
    $judge = app(SentenceJudge::class);

    $judge->submit($world, ['Věta jmenuje Janu.'], $this->same, ['waiting_total' => 1], $this->same);
    $judge->submit($world, ['Věta jmenuje Janu.'], $this->same, ['waiting_total' => 2], $this->same);
    $judge->submit($world, ['Věta jmenuje Petra.'], $this->same, ['waiting_total' => 1], $this->same);
    $judge->submit($world, ['Věta jmenuje Janu.'], $this->same, ['waiting_total' => 1], $this->same);

    $ids = array_column($export->document()['items'], 'id');
    expect($ids)->toHaveCount(3)
        ->and(array_column($export->judgments(), 'id'))->toBe([$ids[0], $ids[1], $ids[2], $ids[0]]);
});
