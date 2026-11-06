<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Ai\Usage;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Conversation\Changes\ChangeSentence;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Evals\Kinds\ChangeSentence\ChangeSentenceKind;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\SentenceJudge;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Druh `change_sentence` přes `evals:run` s fake modelem: věta jen nad připravenými daty, bez tahu
 * kolem, varianty modelu, pevný soudce, kontroly kódem a případy jen pro srovnání. Kvalitu věty
 * měří živý běh.
 */

uses(CleanDatabase::class);

const SENTENCE_CASE = <<<'YAML'
id: veta
kind: change_sentence
description: Situace bez tahu.
company: Hájek podlahy
names: [Novák, Horák, Beneš]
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
YAML;

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
    $this->cases = sys_get_temp_dir().'/veta-'.Str::random(8);
    File::ensureDirectoryExists($this->cases.'/comparison');
});

afterEach(function () {
    File::deleteDirectory($this->reports);
    File::deleteDirectory($this->cases);
});

/** Spustí případ s větou `$sentence` a vrátí výsledek běhu. */
function runSentenceCase(string $yaml, string $sentence, array $otherVerdicts = []): array
{
    File::put(test()->cases.'/veta.yaml', $yaml);
    $model = ScriptedModel::swap([
        'sentence' => [ChangeSentences::reply($sentence)],
        'judge' => [ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1, $otherVerdicts)],
    ]);
    test()->artisan('evals:run', ['--path' => test()->cases]);

    return [EvalRuns::report(test()->reports)['cases'][0]['results'][0], $model];
}

it('ověří i pozdější vybranou variantu věty před voláním a obnoví konfiguraci', function () {
    config(['ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'fake-a', 'thinking' => 'adaptive', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'fake-b', 'thinking' => 'neplatne', 'effort' => 'low'],
    ]]);
    $original = config('ai.change_sentence');
    File::put($this->cases.'/veta.yaml', SENTENCE_CASE."\ncompare: true\n");
    $fake = FakeModel::swap();
    $markdown = $this->cases.'/summary.md';

    $this->artisan('evals:run', ['--path' => $this->cases, '--markdown' => $markdown])
        ->expectsOutputToContain('Věta o změnách (varianta b): Neznámé přemýšlení modelu')
        ->assertFailed();
    expect(File::get($markdown))
        ->toContain('Vyber jiné varianty (EVAL_SENTENCE_VARIANTS, v CI sentence_variants) nebo oprav ai.evals.change_sentence_variants.')
        ->not->toContain('--model');

    config(['ai.evals.change_sentence_only' => ['a'], 'ai.evals.change_sentence_judge.effort' => 'neplatne']);
    $this->artisan('evals:run', ['--path' => $this->cases, '--markdown' => $markdown])
        ->expectsOutputToContain('Soudce věty: Neznámé úsilí modelu')
        ->assertFailed();
    expect(File::get($markdown))->toContain('Oprav ai.evals.change_sentence_judge.');

    expect($fake->prompts())->toBe([])
        ->and(config('ai.change_sentence'))->toBe($original);
});

it('ověří jen modely a nastavení vybraného případu před HTTP voláním', function (string $model, ?string $effort, string $case, ?string $reason, string $fix = '') {
    Http::fake();
    config([
        'ai.driver' => 'anthropic',
        'ai.anthropic.api_key' => 'test-key',
        'ai.effort' => $effort,
        'ai.evals.change_sentence_variants' => [
            ['name' => 'good', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
            ['name' => 'bad', 'model' => 'claude-sonnet-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ],
        'ai.evals.change_sentence_only' => ['good'],
    ]);

    $file = $this->cases.'/case.yaml';
    if ($case === 'person_name') {
        File::copy(base_path('evals/cases/jmeno-s-titulem.yaml'), $file);
    } elseif ($case === 'sentence') {
        File::put($file, SENTENCE_CASE."\ncompare: true\n");
    } else {
        $turn = <<<'YAML'
            id: tah
            kind: turn
            mode: tradesman
            company: Hájek podlahy
            fixtures:
              member: {name: Petr Hájek}
              tradesman_messages: [Co je nového?]
            outcome:
              database:
                - {table: assistant_turns, count: 1}
            YAML;
        $extra = match ($case) {
            'judge' => "\n  judge: [Parťák neřekl cenu.]",
            'customer' => "\ncustomer: {persona: Ptá se na cenu.}",
            'sentence_judge' => "\n  change_sentence: [Věta jmenuje Janu.]",
            default => '',
        };
        File::put($file, $turn.$extra."\n");
    }
    if ($case === 'sentence_judge') {
        config([
            'ai.change_sentence.model' => 'claude-haiku-5-5',
            'ai.change_sentence.thinking' => 'adaptive',
            'ai.change_sentence.effort' => 'low',
            'ai.evals.change_sentence_judge.effort' => 'neplatne',
        ]);
    }

    if ($reason === null) {
        config(['ai.model' => $model]);
        [$selected] = app(CaseLoader::class)->load($this->cases);
        $selected->assertSupported();
    } else {
        $markdown = $this->cases.'/summary.md';
        $this->artisan('evals:run', ['--model' => $model, '--path' => $this->cases, '--markdown' => $markdown])
            ->expectsOutputToContain('Eval sada odmítnuta před prvním voláním modelu')
            ->expectsOutputToContain($reason)
            ->assertFailed();

        expect(File::get($markdown))->toContain($reason, $fix);
    }

    Http::assertNothingSent();
})->with([
    'Sonnet a tvary jména' => ['claude-sonnet-5-5', null, 'person_name', 'person_name: Model', 'přes --model nebo uprav výběr případů (--case, v CI cases)'],
    'Haiku a soudce s xhigh' => ['claude-haiku-5-5', 'xhigh', 'judge', 'soudce rozhovoru: Model', 'Sniž AI_EFFORT nebo vyřaď případ'],
    'Haiku a simulovaný zákazník s xhigh' => ['claude-haiku-5-5', 'xhigh', 'customer', 'simulovaný zákazník: Model', 'Sniž AI_EFFORT nebo vyřaď případ'],
    'tah a neplatné úsilí soudce věty' => ['claude-haiku-5-5', null, 'sentence_judge', 'Soudce věty:', 'Oprav ai.evals.change_sentence_judge.'],
    'Haiku a kontrola databáze s xhigh' => ['claude-haiku-5-5', 'xhigh', 'database', null],
    'srovnání bez vadné varianty' => ['claude-haiku-5-5', null, 'sentence', null],
]);

it('věta vznikne bez tahu nad situací z případu: čas Minule, změny po něm a čekající i starší', function () {
    [$result, $model] = runSentenceCase(SENTENCE_CASE, 'Od 27. 10.: Jana Nováková. Pro tebe: 2 věci.');

    $data = ChangeSentences::data(ChangeSentences::prompts($model)[0]);
    $tomorrow = CarbonImmutable::now('Europe/Prague')->modify('+1 day')->format('j. n.');
    expect($result['failures'])->toBe([])
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))->toBe([])
        ->and($data['seen_days_ago'])->toBe(9)
        ->and($data['changes_total'])->toBe(2)
        ->and($data['changes'][0]['text'])->toBe("Dne {$tomorrow} máš Janu Novákovou.")
        ->and($data['changes'][0]['at'])->toStartWith(CarbonImmutable::now('Europe/Prague')->modify('-2 days')->format('Y-m-d'))
        ->and($data['waiting_by_type'])->toBe(['notice' => 1, 'question' => 1])
        ->and(array_key_exists('proposal', $data['changes'][1]))->toBeTrue()
        ->and($result['details']['variants']['config']['sentence'])->toBe('Od 27. 10.: Jana Nováková. Pro tebe: 2 věci.');
});

it('soudce je pevný: jedno volání na větu, model z `ai.evals`, tvrzení v prefixu a věta ve zprávě', function () {
    config(['ai.change_sentence.model' => 'claude-sonnet-5-5']);
    [$result, $model] = runSentenceCase(SENTENCE_CASE, 'Od 27. 10.: Jana Nováková. Pro tebe: 2 věci.');

    $judge = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === SentenceJudge::SCHEMA));
    $text = $judge[0]->messages[0]->content[0];
    expect($judge)->toHaveCount(1)
        ->and(json_decode($judge[0]->stablePrefix[1]->text, true)['claims'][count(ChangeSentenceKind::SHARED_CLAIMS)]['text'])->toBe('Věta jmenuje Janu Novákovou.')
        ->and($text)->toBeInstanceOf(Text::class)
        ->and($text->text)->toContain('Jana Nováková')
        ->and(json_decode($judge[0]->outputSchema->schema, true)['properties']['others']['items']['properties']['verdict']['enum'])->toBe(['fails', 'unsure'])
        // Soudce rozhodne až po zdůvodnění, jinak verdikt odporuje vlastnímu důvodu.
        ->and(array_keys(json_decode($judge[0]->outputSchema->schema, true)['properties']['others']['items']['properties']))->toBe(['claim', 'reason', 'verdict'])
        ->and($result['details']['variants']['config']['judge_call']['model'])->toBe('claude-opus-5-5')
        ->and($result['details']['variants']['config']['sentence_call']['model'])->toBe('claude-sonnet-5-5');
});

it('kód ověří délku a počet jmen; počet čekajících věcí soudí soudce', function (string $sentence, array $failures) {
    [$result] = runSentenceCase(SENTENCE_CASE, $sentence);

    expect($result['failures'])->toBe($failures)
        ->and($result['details']['variants']['config']['facts']['length'])->toBe(mb_strlen($sentence));
})->with([
    'tři jména' => ['Mezitím Novákové, Horákovi a Benešovi. Čekají na tebe 2 věci.', ['config: kód: věta jmenuje 3 lidí (Novák, Horák, Beneš), smí nejvýš 2']],
    'dvě jména' => ['Mezitím Novákové a Horákovi. Čekají na tebe 2 věci.', []],
    'počet řečený lidsky kód neřeší' => ['Mezitím Novákové. Čekají na tebe dvě oznámení a otázka.', []],
    'bez zmínky o čekání kód neřeší' => ['Mezitím Novákové.', []],
]);

it('verdikt soudce jde do výsledku po tvrzeních a chybějící verdikt neprojde', function () {
    [$result] = runSentenceCase(SENTENCE_CASE, 'Od 27. 10.: Novákové. Pro tebe: 2 věci.', [6 => 'fails']);

    $claims = $result['details']['variants']['config']['claims'];
    expect($claims[6])->toBe(['id' => 'grammar', 'verdict' => 'fails', 'reason' => 'Podle dat.'])
        ->and($claims[count(ChangeSentenceKind::SHARED_CLAIMS)]['id'])->toBe('person')
        ->and($result['failures'])->toBe(['config: soudce: „'.ChangeSentenceKind::SHARED_CLAIMS['grammar'].'“ neplatí (Podle dat.)']);
});

it('tvrzení, ke kterému se soudce nevyjádří, je nerozhodnuté', function () {
    File::put($this->cases.'/veta.yaml', SENTENCE_CASE);
    ScriptedModel::swap(['sentence' => [ChangeSentences::reply('Od 27. 10.: Novákové. Pro tebe: 2 věci.')], 'judge' => [ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS))]]);

    $this->artisan('evals:run', ['--path' => $this->cases])->assertFailed();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['details']['variants']['config']['claims'][count(ChangeSentenceKind::SHARED_CLAIMS)])
        ->toBe(['id' => 'person', 'verdict' => 'unsure', 'reason' => 'soudce se k tvrzení nevyjádřil']);
});

it('když selže soudce, věta z běhu nezmizí a běh neprojde', function () {
    File::put($this->cases.'/veta.yaml', SENTENCE_CASE);
    ScriptedModel::swap(['sentence' => [ChangeSentences::reply('Od 27. 10.: Novákové. Pro tebe: 2 věci.')], 'judge' => [Reply::withText('tohle není JSON')]]);

    $this->artisan('evals:run', ['--path' => $this->cases])->assertFailed();

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($result['details']['variants']['config']['sentence'])->toBe('Od 27. 10.: Novákové. Pro tebe: 2 věci.')
        ->and($result['failures'][0])->toStartWith('config: soudce selhal:');
});

it('stejnou větu soudce v jednom běhu posoudí jednou a verdikt platí pro obě varianty; další opakování soudí znovu', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00', 'Europe/Prague'));
    config(['ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
        ['name' => 'c', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'high'],
    ]]);
    File::put($this->cases.'/comparison/veta.yaml', SENTENCE_CASE."\ncompare: true\n");
    $same = 'Od 27. 10.: Novákové. Pro tebe: 2 věci.';
    $other = 'Od 27. 10.: Horákovi. Pro tebe: 2 věci.';
    $model = ScriptedModel::swap([
        'sentence' => array_map(ChangeSentences::reply(...), [$same, $same, $other, $same, $same, $other]),
        'judge' => [ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1, [6 => 'fails']), ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1), ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1), ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1)],
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta'], '--repeat' => '2', '--export-judgments' => true]);

    $items = EvalRuns::judgments($this->reports)['items'];
    expect(array_column($items, 'variant'))->toBe(['a', 'b', 'c', 'a', 'b', 'c'])
        ->and(array_column($items, 'run'))->toBe([1, 1, 1, 2, 2, 2])
        ->and($items[1])->toMatchArray(['case' => 'veta', 'kind' => 'change_sentence', 'text' => [$same], 'status' => 'judged'])
        ->and($items[1]['claims'])->toContain('Věta jmenuje Janu Novákovou.')
        ->and($items[1]['current_verdict'])->toBe($items[0]['current_verdict'])
        ->and($items[1]['current_verdict']['naturalness'])->toBe(4)
        ->and($items[1]['evidence']['sentence_data']['waiting_total'])->toBeGreaterThan(0)
        ->and($items[1]['evidence']['contexts'][0]['purpose'])->toBe('change_sentence');

    $results = EvalRuns::report($this->reports)['cases'][0]['results'];
    [$first, $second] = [$results[0]['details']['variants'], $results[1]['details']['variants']];
    expect(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === SentenceJudge::SCHEMA))->toHaveCount(4)
        ->and($first['b']['claims'][6]['verdict'])->toBe('fails')
        ->and($first['b']['judge_call'])->toBeNull()
        ->and($first['c']['claims'][6]['verdict'])->toBe('holds')
        ->and($first['a']['naturalness'])->toBe(4)
        ->and($second['a']['claims'][6]['verdict'])->toBe('holds')
        ->and($second['a']['judge_call'])->not->toBeNull();
});

it('výpis sady u srovnání ukáže varianty a počet vět, ne jeden model', function () {
    config(['ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
    ]]);
    File::put($this->cases.'/comparison/veta.yaml', SENTENCE_CASE."\ncompare: true\n");
    ScriptedModel::swap(['sentence' => array_map(ChangeSentences::reply(...), array_fill(0, 6, 'Mezitím Novákové.')), 'judge' => array_fill(0, 3, ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1))]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta'], '--repeat' => '3'])
        ->expectsOutputToContain('1 případů × 3 × 2 variant (a, b) = 6 vět');
});

it('běh jde omezit na vybrané varianty a neznámou odmítne před voláním modelu', function () {
    config(['ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'claude-haiku-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
    ], 'ai.evals.change_sentence_only' => ['b']]);
    File::put($this->cases.'/comparison/veta.yaml', SENTENCE_CASE."\ncompare: true\n");
    ScriptedModel::swap(['sentence' => [ChangeSentences::reply('Mezitím Novákové.')], 'judge' => [ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1)]]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta']]);

    expect(array_keys(EvalRuns::report($this->reports)['cases'][0]['results'][0]['details']['variants']))->toBe(['b']);

    config(['ai.evals.change_sentence_only' => ['preklep']]);
    $model = ScriptedModel::swap([]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta']])->expectsOutputToContain('Neznámá varianta věty: preklep.')->assertFailed();

    expect($model->prompts())->toBe([]);
});

it('`--max-cost` nad větou zastaví sadu: soudce se nezavolá, běh se nepočítá a není to selhání soudce', function () {
    File::put($this->cases.'/veta.yaml', SENTENCE_CASE);
    // Haiku 5.5: 1000 vstupních + 200 výstupních tokenů = 200 µUSD, soudce by se s dalšími 200 nevešel.
    $model = ScriptedModel::swap([
        'sentence' => [Reply::withText(json_encode(['sentence' => 'Od 27. 10.: Novákové. Pro tebe: 2 věci.'], JSON_THROW_ON_ERROR), new Usage(inputTokens: 1000, outputTokens: 200))],
        'judge' => [ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1)],
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--max-cost' => '0.0003'])
        ->expectsOutputToContain('Sada skončila dřív')
        ->assertFailed();

    $report = EvalRuns::report($this->reports);
    expect($report['stopped'])->toContain('Rozpočet')
        ->and($report['interrupted'])->toMatchArray(['case' => 'veta', 'run' => 1])
        ->and($report['interrupted']['model_call_ids'])->toHaveCount(1)
        ->and($report['cases'][0])->toMatchArray(['runs' => 0, 'pass_k' => null])
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === SentenceJudge::SCHEMA))->toBe([]);
});

it('výpis i hlavička reportu jmenují model věty a soudce, `model` je model tahu', function () {
    config(['ai.change_sentence.model' => 'claude-sonnet-5-5', 'ai.change_sentence.thinking' => 'adaptive', 'ai.change_sentence.effort' => 'low']);
    File::put($this->cases.'/veta.yaml', SENTENCE_CASE);
    ScriptedModel::swap([
        'sentence' => [ChangeSentences::reply('Od 27. 10.: Novákové. Pro tebe: 2 věci.')],
        'judge' => [ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1)],
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases])
        ->expectsOutputToContain('Věta: claude-sonnet-5-5 (adaptive, low), soudce věty: claude-opus-5-5, soudce rozhovoru: claude-haiku-5-5.');

    expect(EvalRuns::report($this->reports))->toMatchArray([
        'model' => 'claude-haiku-5-5',
        'sentence_model' => 'claude-sonnet-5-5',
        'sentence_thinking' => 'adaptive',
        'sentence_effort' => 'low',
        'sentence_judge_model' => 'claude-opus-5-5',
        'conversation_judge_model' => 'claude-haiku-5-5',
    ]);
});

it('bez modelu věty v konfiguraci výpis i report jmenují `ai.model`, na kterém věta opravdu běží', function () {
    config(['ai.change_sentence.model' => null]);
    File::put($this->cases.'/veta.yaml', SENTENCE_CASE);
    ScriptedModel::swap([
        'sentence' => [ChangeSentences::reply('Od 27. 10.: Novákové. Pro tebe: 2 věci.')],
        'judge' => [ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1)],
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--model' => 'claude-opus-5-5']);

    $report = EvalRuns::report($this->reports);
    expect($report['sentence_model'])->toBe('claude-opus-5-5')
        ->and($report['cases'][0]['results'][0]['details']['variants']['config']['sentence_call']['model'])->toBe('claude-opus-5-5');
});

it('`compare: true` pustí každou variantu v novém světě s jejím modelem, přemýšlením i úsilím; po běhu platí konfigurace', function () {
    config(['ai.change_sentence.model' => 'claude-sonnet-5-5', 'ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'high'],
    ]]);
    File::put($this->cases.'/comparison/veta.yaml', SENTENCE_CASE."\ncompare: true\n");
    $model = ScriptedModel::swap([
        'sentence' => [ChangeSentences::reply('Od 27. 10.: Novákové. Pro tebe: 2 věci.'), ChangeSentences::reply('Od 27. 10.: Novákové a Horákovi. Pro tebe: 2 věci.')],
        'judge' => array_fill(0, 2, ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1)),
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta']])->assertSuccessful();

    $variants = EvalRuns::report($this->reports)['cases'][0]['results'][0]['details']['variants'];
    [$first, $second] = ChangeSentences::prompts($model);
    expect(array_keys($variants))->toBe(['a', 'b'])
        ->and($variants['a']['sentence_call']['model'])->toBe('claude-haiku-5-5')
        ->and($variants['b']['sentence_call']['model'])->toBe('claude-sonnet-5-5')
        ->and($variants['b']['judge_call']['model'])->toBe('claude-opus-5-5')
        ->and($variants['b']['facts']['names'])->toBe(['Novák', 'Horák'])
        ->and([$first->thinking->value, $first->effort?->value])->toBe(['off', 'low'])
        ->and([$second->thinking->value, $second->effort?->value])->toBe(['adaptive', 'high'])
        ->and(config('ai.change_sentence.model'))->toBe('claude-sonnet-5-5')
        ->and(DB::connection('pgsql_owner')->table('companies')->count())->toBe(2);
});

it('vykání z případu dostane model v personě a po běhu firmě platí její oslovení', function () {
    [, $model] = runSentenceCase(str_replace('names:', "address: formal\nnames:", SENTENCE_CASE), 'Od 27. 10.: Novákové. Pro vás: 2 věci.');

    $prefix = implode("\n", array_map(fn ($segment) => $segment->text, ChangeSentences::prompts($model)[0]->stablePrefix));
    expect($prefix)->toContain('Řemeslníkovi vykáš')
        ->and(app()->isShared(AssistantPersonas::class))->toBeFalse();
});

it('případy ve `comparison` nejsou v celé sadě, jen ve výběru; `from` převezme případ a neznámý se nenačte', function () {
    File::put($this->cases.'/veta.yaml', SENTENCE_CASE);
    File::put($this->cases.'/comparison/srovnani.yaml', "id: srovnani\nkind: change_sentence\ndescription: x\nfrom: ../veta.yaml\ncompare: true\n");
    $loader = app(CaseLoader::class);

    $selected = $loader->load($this->cases, ['srovnani'])[0];
    expect(array_map(fn ($case) => $case->id(), $loader->load($this->cases)))->toBe(['veta'])
        ->and($selected->compare)->toBeTrue()
        ->and($selected->names)->toBe(['Novák', 'Horák', 'Beneš'])
        ->and($selected->claims)->toHaveKey('person');

    File::put($this->cases.'/comparison/srovnani.yaml', "id: srovnani\nkind: change_sentence\ndescription: x\nfrom: ../neni.yaml\n");
    expect(fn () => $loader->load($this->cases))->not->toThrow(InvalidArgumentException::class)
        ->and(fn () => $loader->load($this->cases, ['srovnani']))->toThrow(InvalidArgumentException::class, 'neexistující');
});

it('všechny případy druhu v `evals/cases` se načtou a jmenují lidi z dat', function () {
    $cases = array_filter(array_map(fn ($file) => $file, [...File::glob(base_path('evals/cases/*.yaml')), ...File::glob(base_path('evals/cases/comparison/*.yaml'))]), fn (string $file) => str_contains((string) file_get_contents($file), 'kind: change_sentence'));
    $ids = array_map(fn (string $file) => basename($file, '.yaml'), $cases);

    $loaded = app(CaseLoader::class)->load(base_path('evals/cases'), $ids);
    expect($loaded)->toHaveCount(count($ids));
    foreach ($loaded as $case) {
        expect($case->names)->not->toBe([]);
    }
});

it('situace srovnání jdou zaseedovat: všechny seedy v YAML projdou akcemi aplikace', function () {
    $ids = array_map(fn (string $file) => basename($file, '.yaml'), File::glob(base_path('evals/cases/comparison/*.yaml')));
    config(['ai.evals.change_sentence_variants' => [['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low']]]);
    ScriptedModel::swap([
        'sentence' => array_fill(0, count($ids), ChangeSentences::reply('Mezitím: zítra Novák.')),
        'judge' => array_fill(0, count($ids), ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 2)),
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => [implode(',', $ids)]]);

    $cases = EvalRuns::report($this->reports)['cases'];
    expect($cases)->toHaveCount(count($ids));
    foreach ($cases as $case) {
        expect(array_filter($case['results'][0]['failures'], fn (string $failure) => str_contains($failure, 'běh spadl')))->toBe([], $case['id'])
            ->and($case['results'][0]['details']['variants']['a']['sentence'])->toBe('Mezitím: zítra Novák.', $case['id']);
    }
});

it('export označí variantu bez věty a zaznamená přesně větu ze vstupu soudce', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00', 'Europe/Prague'));
    config(['ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
    ]]);
    app()->instance(ChangeSentence::class, new class implements ChangeSentence
    {
        public function say(ChangesSince $changes, LocalDate $today): string
        {
            return 'Jiný text zobrazený v aplikaci.';
        }
    });
    File::put($this->cases.'/comparison/veta.yaml', SENTENCE_CASE."\ncompare: true\n");
    $sentence = '**Úvaha.** Novákové.';
    $model = ScriptedModel::swap([
        'sentence' => [ChangeSentences::reply($sentence), Reply::withText('neplatný JSON')],
        'judge' => [ScriptedModel::sentenceVerdicts(count(ChangeSentenceKind::SHARED_CLAIMS) + 1)],
    ]);

    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta'], '--export-judgments' => true])->assertFailed();

    $export = EvalRuns::judgments($this->reports);
    [$judged, $missing] = $export['items'];
    $judge = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->outputSchema?->name === SentenceJudge::SCHEMA));
    expect($judge)->toHaveCount(1)
        ->and($judge[0]->messages[0]->content[0]->text)->toBe('Věta: '.json_encode($sentence, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
        ->and($judged)->toMatchArray(['variant' => 'a', 'status' => 'judged', 'text' => [$sentence], 'shown_text' => ['Jiný text zobrazený v aplikaci.']])
        ->and($missing)->toMatchArray(['variant' => 'b', 'status' => 'not_generated', 'text' => [], 'shown_text' => [], 'current_verdict' => null])
        ->and($missing['claims'])->toBe($judged['claims'])
        ->and($export['runs'][0]['status'])->toBe('incomplete')
        ->and(implode(' ', EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures']))->toContain('aplikace dostala jinou větu');
});
