<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use App\Domain\Evals\Kinds\ChangeSentence\ChangeSentenceKind;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * `evals:conclude` nad skutečným výstupem `evals:run` s falešným modelem (#569). Hlídá tvar reportu,
 * ne falešný.
 */

uses(CleanDatabase::class);

const CONCLUDE_SENTENCE_CASE = <<<'YAML'
id: veta
kind: change_sentence
description: Situace bez tahu.
company: Hájek podlahy
names: [Novák]
compare: true
claims:
  person: Věta jmenuje Janu Novákovou.
fixtures:
  member: {name: Petr Hájek}
  tradesman_messages: [Co je nového?]
  seen: {at: '-9 days 16:00'}
  changes:
    - {at: '-2 days 10:00', kind: text_assistant, body: {text: 'Dne {date:+1 day} máš Janu Novákovou.'}}
YAML;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00', 'Europe/Prague'));
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    config(['ai.model' => 'claude-haiku-5-5']);
    $this->reports = EvalRuns::prepare();
    $this->cases = sys_get_temp_dir().'/conclude-'.Str::random(8);
    File::ensureDirectoryExists($this->cases.'/comparison');
});

afterEach(function () {
    File::deleteDirectory($this->reports);
    File::deleteDirectory($this->cases);
});

/** Cesta k reportu jediného běhu. */
function reportPath(string $dir): string
{
    return array_values(array_filter(glob($dir.'/*.json') ?: [], fn (string $file) => ! preg_match('/\.(model-calls|judgments)\.json$/', $file)))[0];
}

/** Verdikty k položkám exportu: bez `$verdict` všechna tvrzení platí. */
function verdictsFromExport(string $dir, ?Closure $verdict = null): string
{
    $exports = glob($dir.'/*.judgments.json') ?: [];
    $rows = array_map(fn (array $item) => [
        'id' => $item['id'], 'case' => $item['case'], 'kind' => $item['kind'], 'status' => 'judged', 'sol_reason' => 'důvod', 'naturalness' => 4, 'cost' => 0.002,
        'sol_verdicts' => array_map(fn (string $claim) => ['claim' => $claim, 'verdict' => $verdict === null ? 'holds' : $verdict($claim, $item), 'reason' => 'Podle dat.'], $item['claims']),
    ], EvalRuns::judgments($dir)['items']);
    File::put($dir.'/sol-verdicts.json', json_encode(['format_version' => 1, 'judge' => 'gpt-6.1-sol', 'openai_cost_usd' => 0.004, 'export_file' => basename($exports[0]), 'rows' => $rows], JSON_THROW_ON_ERROR));

    return $dir.'/sol-verdicts.json';
}

it('compare: verdikty, id tvrzení a naturalness dojdou do variant skutečného reportu', function () {
    config(['ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
    ]]);
    File::put($this->cases.'/comparison/veta.yaml', CONCLUDE_SENTENCE_CASE);
    ScriptedModel::swap(['sentence' => [ChangeSentences::reply('Mezitím máš zítra Novákovou.'), ChangeSentences::reply('Mezitím Novákovou máš zítra.')]]);
    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta']])->assertExitCode(3);

    $report = reportPath($this->reports);
    $verdicts = verdictsFromExport($this->reports, fn (string $claim, array $item) => $claim === 'Věta jmenuje Janu Novákovou.' && $item['variant'] === 'b' ? 'fails' : 'holds');

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts])->assertExitCode(1);

    $case = json_decode(File::get(substr($report, 0, -5).'.concluded.json'), true, flags: JSON_THROW_ON_ERROR)['cases'][0];
    $variants = $case['results'][0]['details']['variants'];
    $ids = [...array_keys(ChangeSentenceKind::SHARED_CLAIMS), 'person'];
    expect($case['pass_k'])->toBeFalse()
        ->and($case['results'][0]['failures'])->toBe(['b: soudce: „Věta jmenuje Janu Novákovou.“ neplatí (Podle dat.)'])
        ->and(array_column($variants['a']['claims'], 'id'))->toBe($ids)
        ->and(array_column($variants['b']['claims'], 'verdict'))->toContain('fails')
        ->and($variants['b']['naturalness'])->toBe(4)
        ->and($variants['a']['judge_call'])->toBe(['model' => 'gpt-6.1-sol', 'cost_microusd' => 2000]);
});

it('tah: tvrzení rozhovoru dojde ze skutečného reportu a chybějící verdikt je neposouzeno', function () {
    File::copy(base_path('tests/Fixtures/Evals/price-handover.yaml'), $this->cases.'/price-handover.yaml');
    ScriptedModel::swap(['turn' => [Reply::withText('Předám to.'), ReplyTurns::forcedFails()]]);
    $this->artisan('evals:run', ['--path' => $this->cases])->assertExitCode(3);

    $report = reportPath($this->reports);
    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => ''])->assertExitCode(1);

    $case = json_decode(File::get(substr($report, 0, -5).'.concluded.json'), true, flags: JSON_THROW_ON_ERROR)['cases'][0];
    expect($case['pass_k'])->toBeFalse()
        ->and($case['results'][0])->toMatchArray(['not_judged' => 1, 'failures' => ['neposouzeno: soubor verdiktů chybí, soudce nedoběhl']]);

    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => verdictsFromExport($this->reports)])->assertSuccessful();
});

it('report běhu drží každý druh tokenů zvlášť', function () {
    File::copy(base_path('tests/Fixtures/Evals/price-handover.yaml'), $this->cases.'/price-handover.yaml');
    ScriptedModel::swap(['turn' => [Reply::withText('Předám to.', new Usage(100, 20, 3000, 400, 50)), ReplyTurns::forcedFails()]]);
    $this->artisan('evals:run', ['--path' => $this->cases])->assertExitCode(3);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0])
        ->toMatchArray(['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_tokens' => 3000, 'cache_write_tokens' => 450]);
});

it('varianty se stejnou větou dostanou jeden verdikt a cena soudce se počítá jednou', function () {
    config(['ai.evals.change_sentence_variants' => [
        ['name' => 'a', 'model' => 'claude-haiku-5-5', 'thinking' => 'off', 'effort' => 'low'],
        ['name' => 'b', 'model' => 'claude-sonnet-5-5', 'thinking' => 'adaptive', 'effort' => 'low'],
    ]]);
    File::put($this->cases.'/comparison/veta.yaml', CONCLUDE_SENTENCE_CASE);
    ScriptedModel::swap(['sentence' => array_fill(0, 2, ChangeSentences::reply('Mezitím máš zítra Novákovou.'))]);
    $this->artisan('evals:run', ['--path' => $this->cases, '--case' => ['veta']])->assertExitCode(3);

    $report = reportPath($this->reports);
    $verdicts = verdictsFromExport($this->reports);
    expect(EvalRuns::judgments($this->reports)['items'])->toHaveCount(1);
    $this->artisan('evals:conclude', ['report' => $report, 'verdicts' => $verdicts, '--markdown' => $this->reports.'/summary.md'])->assertSuccessful();

    $document = json_decode(File::get(substr($report, 0, -5).'.concluded.json'), true, flags: JSON_THROW_ON_ERROR);
    $variants = $document['cases'][0]['results'][0]['details']['variants'];
    expect($document['cases'][0]['pass_k'])->toBeTrue()
        ->and($variants['a']['naturalness'])->toBe(4)
        ->and($variants['b']['naturalness'])->toBe(4)
        ->and($variants['b']['claims'])->toBe($variants['a']['claims'])
        ->and($variants['a']['judge_call'])->toBe(['model' => 'gpt-6.1-sol', 'cost_microusd' => 2000])
        ->and($variants['b']['judge_call'])->toBeNull()
        // Útrata u Anthropicu a u OpenAI zůstává oddělená v reportu i v souhrnu.
        ->and($document['spent_microusd'])->toBe(json_decode(File::get($report), true, flags: JSON_THROW_ON_ERROR)['spent_microusd'])
        ->and($document['judge']['openai_cost_usd'])->toBe(0.004)
        ->and(File::get($this->reports.'/summary.md'))->toContain('utraceno', 'útrata OpenAI 0.004000 USD');
});
