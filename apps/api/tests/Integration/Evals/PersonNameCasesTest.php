<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use Illuminate\Support\Facades\File;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;

/*
 * Druh eval případu `person_name` (#458) s fake modelem: běží skutečná otázka PersonNameAsk a každé
 * pole se porovná přesně. Kvalitu jmen měří běh se skutečným modelem, tady jen že kontrola kontroluje.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

function horakovaAnswer(array $override = []): Reply
{
    return Reply::withText(json_encode(['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou', 'gender' => 'female', ...$override], JSON_THROW_ON_ERROR));
}

it('správné tvary projdou', function () {
    FakeModel::swap([horakovaAnswer()]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['person-name-with-title']])->assertSuccessful();

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($result['passed'])->toBeTrue()->and($result['details']['forms']['short_name'])->toBe('Horáková');
});

it('jeden špatný pád případ shodí a report ho jmenuje', function () {
    FakeModel::swap([horakovaAnswer(['instrumental' => 'Horákové'])]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['person-name-with-title']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe(['instrumental: „Horákové“, čekáno Horákovou']);
});

it('nejistý rod je odpověď, kterou případ umí čekat i vytknout', function () {
    FakeModel::swap([horakovaAnswer(['gender' => 'unknown'])]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['person-name-with-title']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toBe(['gender: „unknown“, čekáno female']);
});
