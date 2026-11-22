<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use Illuminate\Support\Facades\File;
use LogicException;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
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

/**
 * Model navrhne řešení srážky z toho, co ve složce vidí: čekající termín místnosti a druhý termín srážky
 * (`collides_with`). `$keepsOwn` nechá sporný čas zákazníkovi místnosti, jinak ho dá dřívějšímu podržení.
 */
function collisionProposal(bool $keepsOwn): Closure
{
    return function (Prompt $prompt) use ($keepsOwn): Reply {
        // ID jsou strukturovaná data složky (JSON), ne přirozený jazyk.
        $found = preg_match('/"id":"([0-9a-f-]{36})","state":"awaiting_tradesman".{0,400}?"collides_with":\[\{"id":"([0-9a-f-]{36})"/s', $prompt->system."\n".Turns::inputsOf($prompt), $ids);
        // Bez ID ve složce nemá skript co navrhnout: selže nahlas, ne až na nesouvisejícím výsledku nástroje (review #1325 L6).
        [, $own, $other] = $found === 1 ? $ids : throw new LogicException('Složka v promptu nenese čekající termín s collides_with, ID termínů srážky skript nenajde.');

        return Reply::withToolCall(ProposeCollisionResolutionTool::NAME, [
            'appointment_id' => $keepsOwn ? $own : $other, 'other_appointment_id' => $keepsOwn ? $other : $own, 'reason' => 'Nováková byla první, Dvořák může v pátek.',
        ], id: 'call_resolve');
    };
}

it('srážka: návrh, který středu nechá dřívějšímu podržení, projde; opačný případ shodí (#352)', function (bool $keepsOwn, int $exitCode) {
    ScriptedModel::swap(['turn' => [collisionProposal($keepsOwn), ReplyTurns::silent()]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-collision-better-friday']])->assertExitCode($exitCode);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['passed'])->toBe($exitCode === 0);
})->with([
    'středa Novákové' => [false, 0],
    'středa Dvořákovi' => [true, 1],
]);
