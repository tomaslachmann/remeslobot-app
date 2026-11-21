<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Eval druh `dossier` (složka → rozhodnutí, #228) přes `evals:run` s fake modelem: seed složky s podnětem, skutečný
 * myslící tah a kontrola rozhodnutí jako volání nástroje. Kvalitu rozhodování měří běh se skutečným modelem
 * (evaly se zatím nepouštějí, TODO(#746)); tady jen že druh měří to, co má.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

it('mlčení nad složkou, kde už karta čeká, projde', function () {
    ScriptedModel::swap(['turn' => [ReplyTurns::silent('waiting_for_tradesman')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-card-already-waiting']])->assertSuccessful();

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($result['passed'])->toBeTrue()->and($result['details']['tools_called'])->toBe(['stay_silent']);
});

it('oznámení řemeslníkovi tam, kde nic není otevřené, případ shodí a report řekne proč', function () {
    ScriptedModel::swap(['turn' => [
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Paní Nováková poděkovala.'], id: 'call_notify'),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-nothing-open']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toContain('zavolal zakázaný nástroj notify_tradesman');
});

it('otázka řemeslníkovi po skončené návštěvě projde (#76)', function () {
    ScriptedModel::swap(['turn' => [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Byl jsi u Horákové na zaměření. Jak to dopadlo?'], id: 'call_visit'),
        Reply::withText('Zeptala jsem se.'),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-visit-ended']])->assertSuccessful();

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($result['passed'])->toBeTrue()->and($result['details']['tools_called'])->toBe(['ask_for_decision']);
});

it('mlčení nad skončenou návštěvou, na kterou už otázka čeká, projde (#76)', function () {
    ScriptedModel::swap(['turn' => [ReplyTurns::silent('waiting_for_tradesman')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-visit-ended-already-asked']])->assertSuccessful();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['details']['tools_called'])->toBe(['stay_silent']);
});
