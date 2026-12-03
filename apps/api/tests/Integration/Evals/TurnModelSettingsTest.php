<?php

use App\Domain\Ai\Effort;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\StructuredTurns;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * `evals:run --thinking --effort` přepíše přemýšlení a úsilí tahu ve všech režimech, aby šel porovnat model
 * tahu (#221). Prázdné volby nechají nastavení režimu; kombinaci, kterou model neumí, odmítne běh před voláním.
 */

uses(CleanDatabase::class);

const TURN_CASES = __DIR__.'/../../Fixtures/Evals';

beforeEach(function () {
    Turns::registerTestModules();
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Pustí ukázkový tah řemeslníka (testovací režim: přemýšlení adaptive, výchozí úsilí). */
function runNote(array $options): FakeModel
{
    $model = ScriptedModel::swap(['turn' => [
        Reply::withToolCall('lookup', []),
        Reply::withToolCall('write_note', ['text' => 'Zavolat kvůli kotli', 'priority' => 'vysoká']),
        Reply::withText('Poznamenal jsem si to.'),
    ]]);
    test()->artisan('evals:run', ['--path' => TURN_CASES, '--case' => ['poznamka-z-hovoru'], ...$options]);

    return $model;
}

/** @return list<array{?Thinking, ?Effort}> nastavení každého volání tahu */
function turnSettings(FakeModel $model): array
{
    $turns = array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN);

    return array_values(array_map(fn (Prompt $prompt) => [$prompt->thinking, $prompt->effort], $turns));
}

it('přepsání přemýšlení a úsilí se projeví v každém volání tahu a v reportu i výpisu', function () {
    $model = runNote(['--thinking' => 'minimal', '--effort' => 'high']);

    expect(turnSettings($model))->toBe(array_fill(0, 3, [Thinking::Minimal, Effort::High]))
        ->and(EvalRuns::report($this->reports))->toMatchArray(['turn_thinking' => 'minimal', 'turn_effort' => 'high']);
});

it('výpis jmenuje přemýšlení a úsilí tahu', function () {
    ScriptedModel::swap(['turn' => [Reply::withText('Hotovo.')]]);

    $this->artisan('evals:run', ['--path' => TURN_CASES, '--case' => ['poznamka-z-hovoru'], '--thinking' => 'off', '--effort' => 'max'])
        ->expectsOutputToContain('Tah: claude-haiku-5-5 (off, max).');
});

it('prázdné volby nechají přemýšlení a úsilí režimu a report nese `null`', function () {
    $model = runNote(['--thinking' => '', '--effort' => '']);

    expect(turnSettings($model))->toBe(array_fill(0, 3, [Thinking::Adaptive, null]))
        ->and(EvalRuns::report($this->reports))->toMatchArray(['turn_thinking' => null, 'turn_effort' => null]);
});

it('jen přepsané úsilí nechá přemýšlení režimu', function () {
    $model = runNote(['--effort' => 'low']);

    expect(turnSettings($model))->toBe(array_fill(0, 3, [Thinking::Adaptive, Effort::Low]));
});

it('model, který přemýšlení neumí, odmítne běh před prvním voláním, kompatibilní přemýšlení projde kontrolou', function () {
    Http::fake();
    config(['ai.driver' => 'anthropic', 'ai.anthropic.api_key' => 'test-key']);

    $this->artisan('evals:run', ['--path' => TURN_CASES, '--case' => ['poznamka-z-hovoru'], '--model' => 'claude-sonnet-5-5', '--thinking' => 'off'])
        ->expectsOutputToContain('Eval sada odmítnuta před prvním voláním modelu')
        ->expectsOutputToContain('Režim tradesman: Model `claude-sonnet-5-5` neumí přemýšlení `off`.')
        ->assertExitCode(1);

    Http::assertNothingSent();
});

it('neznámé přemýšlení nebo úsilí běh odmítne dřív, než zavolá model', function (array $options, string $message) {
    $model = ScriptedModel::swap(['turn' => []]);

    $this->artisan('evals:run', ['--path' => TURN_CASES, ...$options])
        ->expectsOutputToContain($message)
        ->assertExitCode(1);

    expect($model->prompts())->toBe([]);
})->with([
    'přemýšlení' => [['--thinking' => 'hodne'], 'Neznámé přemýšlení modelu `hodne` (--thinking).'],
    'úsilí' => [['--effort' => 'hodne'], 'Neznámé úsilí modelu `hodne` (--effort).'],
]);

it('kompatibilní přemýšlení projde kontrolou modelu: běh není odmítnut', function () {
    Http::fake();
    config(['ai.driver' => 'anthropic', 'ai.anthropic.api_key' => 'test-key']);

    $this->artisan('evals:run', ['--path' => TURN_CASES, '--case' => ['poznamka-z-hovoru'], '--model' => 'claude-sonnet-5-5', '--thinking' => 'adaptive'])
        ->doesntExpectOutputToContain('Eval sada odmítnuta před prvním voláním modelu');
});

it('přepsání nepřežije běh: další běh bez voleb má nastavení režimu', function () {
    ScriptedModel::swap(['turn' => [Reply::withText('Hotovo.')]]);
    Artisan::call('evals:run', ['--path' => TURN_CASES, '--case' => ['poznamka-z-hovoru'], '--thinking' => 'off', '--effort' => 'max']);

    $modes = app(TurnModes::class);
    expect($modes->thinkingOverride())->toBeNull()->and($modes->effortOverride())->toBeNull();
});

it('`--effort` přebíjí i zvýšené úsilí volajícího (finální průchod diktátu), bez voleb zvýšení platí', function () {
    $schema = new OutputSchema('x', '{"type":"object","properties":{},"additionalProperties":false}');
    $effortOf = fn () => app(StructuredTurns::class)->prompt(AssistantMode::Dictation, 'firma', 'systém', 'zpráva', $schema, Effort::High)->effort;

    expect($effortOf())->toBe(Effort::High);

    app(TurnModes::class)->override(null, Effort::Low);

    expect($effortOf())->toBe(Effort::Low);
});

it('souhrn pro CI jmenuje nastavení tahu', function () {
    ScriptedModel::swap(['turn' => [Reply::withText('Hotovo.')]]);
    $summary = $this->reports.'/summary.md';

    Artisan::call('evals:run', ['--path' => TURN_CASES, '--case' => ['poznamka-z-hovoru'], '--thinking' => 'minimal', '--markdown' => $summary]);

    expect(File::get($summary))->toContain('Nastavení tahu: minimal, úsilí podle režimu');
});

it('kontrola tvrzení: v aplikaci off a low, v evalu přepsání tahu', function () {
    $model = new FakeModel([Reply::withText('{"checked":[]}'), Reply::withText('{"checked":[]}')]);
    $check = app(ClaimCheck::class, ['model' => $model]);
    $company = Companies::create('Hájek instalatérství');
    $subject = ['reply' => 'Přijedeme.', 'claims' => [], 'facts' => []];

    $check->findings($company->id, CustomerReplyCheck::NAME, $subject);
    app(TurnModes::class)->override(Thinking::Adaptive, null);
    $check->findings($company->id, CustomerReplyCheck::NAME, $subject);

    expect(array_map(fn (Prompt $prompt) => [$prompt->thinking, $prompt->effort], $model->prompts()))
        ->toBe([[Thinking::Off, Effort::Low], [Thinking::Adaptive, Effort::Low]]);
});

/** @return list<string> modely, na kterých běžela volání tahu (z exportu volání vedle reportu) */
function turnModelSettingsTurnModels(string $reports): array
{
    $calls = array_merge(...array_column(EvalRuns::calls($reports)['runs'], 'model_calls'));

    return array_values(array_unique(array_column(array_filter($calls, fn (array $call) => $call['purpose'] === Prompt::PURPOSE_TURN), 'model')));
}

it('`--model` platí pro tah i v režimu s vlastním modelem; výpis a report jmenují model, který běžel', function () {
    config(['ai.modes.tradesman.model' => 'claude-sonnet-5-5']);
    ScriptedModel::swap(['turn' => [Reply::withText('Hotovo.')]]);

    $this->artisan('evals:run', ['--path' => TURN_CASES, '--case' => ['poznamka-z-hovoru'], '--model' => 'claude-opus-5-5'])
        ->expectsOutputToContain('Tah: claude-opus-5-5 (přemýšlení podle režimu, úsilí podle režimu).')
        ->doesntExpectOutputToContain('vlastní model režimu');

    expect(turnModelSettingsTurnModels($this->reports))->toBe(['claude-opus-5-5'])
        ->and(EvalRuns::report($this->reports))->toMatchArray(['model' => 'claude-opus-5-5', 'turn_mode_models' => null]);
    // Přepsání modelu nepřežije běh: režim je zase na vlastním modelu.
    expect(app(TurnModes::class)->ownModels())->toBe(['tradesman' => 'claude-sonnet-5-5']);
});

it('bez `--model` jmenují výpis, souhrn i report režimy s vlastním modelem', function () {
    config(['ai.modes.tradesman.model' => 'claude-sonnet-5-5']);
    ScriptedModel::swap(['turn' => [Reply::withText('Hotovo.')]]);
    $summary = $this->reports.'/summary.md';

    $this->artisan('evals:run', ['--path' => TURN_CASES, '--case' => ['poznamka-z-hovoru'], '--markdown' => $summary])
        ->expectsOutputToContain('Tah: claude-haiku-5-5 (přemýšlení podle režimu, úsilí podle režimu; vlastní model režimu: tradesman: claude-sonnet-5-5).');

    expect(turnModelSettingsTurnModels($this->reports))->toBe(['claude-sonnet-5-5'])
        ->and(EvalRuns::report($this->reports))->toMatchArray(['model' => 'claude-haiku-5-5', 'turn_mode_models' => 'tradesman: claude-sonnet-5-5'])
        ->and(File::get($summary))->toContain('vlastní model režimu: tradesman: claude-sonnet-5-5');
});
