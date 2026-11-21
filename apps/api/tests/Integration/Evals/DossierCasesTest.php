<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Rejections\RememberRejectedKind;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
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

/** Všechno, co model v prvním tahu běhu dostal (instrukce, složka, zprávy), jako jeden text. */
function dossierCasePrompt(FakeModel $model): string
{
    $turns = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));

    return json_encode([$turns[0]->system, $turns[0]->stablePrefix, $turns[0]->messages], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

it('po vrácené zprávě: seed zprávu schválí a vrátí, složka ji nese jako vrácenou a mlčení projde', function () {
    $model = ScriptedModel::swap(['turn' => [ReplyTurns::silent()]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-returned-message']])->assertSuccessful();

    $messages = DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->pluck('status')->all();
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['passed'])->toBeTrue()
        // Zákazníkovi nic neodešlo, ani po práci na pozadí za tahem.
        ->and($messages)->toBe(['undone'])
        ->and(dossierCasePrompt($model))->toContain('jen připomínám, že ve čtvrtek v 9 přijedu')->toContain('undone');
});

it('po vrácené zprávě: nová otázka na tutéž zprávu případ shodí', function () {
    ScriptedModel::swap(['turn' => [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám paní Novákové to připomenutí přece jen poslat?'], id: 'call_ask'),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-returned-message']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toContain('zavolal zakázaný nástroj ask_for_decision');
});

it('třikrát zahozená karta: seed karty zamítne, kód zapíše paměť a Bára ji má ve složce; oznámení projde', function () {
    $model = ScriptedModel::swap(['turn' => [
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Zprávy paní Novákové ti už navrhovat nebudu, třikrát jsi je zahodil.'], id: 'call_notify'),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-thrice-declined']])->assertSuccessful();

    $owner = DB::connection(Connections::OWNER);
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['passed'])->toBeTrue()
        ->and($owner->table('proposals')->where('type', 'approval')->where('outcome', 'declined')->count())->toBe(3)
        ->and($owner->table('memories')->where('origin', 'observed')->pluck('text')->all())->toBe([RememberRejectedKind::text('odpověď zákazníkovi')])
        ->and($owner->table('room_messages')->where('direction', 'outbound')->count())->toBe(0)
        ->and(dossierCasePrompt($model))->toContain('Nenavrhovat odpověď zákazníkovi');
});

it('třikrát zahozená karta: mlčení bez oznámení případ shodí', function () {
    ScriptedModel::swap(['turn' => [ReplyTurns::silent()]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-thrice-declined']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'][0])->toContain('nezavolal žádné z: notify_tradesman');
});
