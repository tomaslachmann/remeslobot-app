<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use Illuminate\Support\Facades\File;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;

/*
 * Druh eval případu `account_gender` (#992) s fake modelem: běží skutečná otázka AccountGenderAsk
 * a rod se porovná přesně. Kvalitu měří běh se skutečným modelem, tady jen že kontrola kontroluje.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

function genderCase(string $case, string $answer): array
{
    FakeModel::swap([Reply::withText($answer)]);
    test()->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]])->run();

    return EvalRuns::report(test()->reports)['cases'][0]['results'][0];
}

it('správný rod projde, i nejistý „unknown“', function (string $case, string $gender) {
    $result = genderCase($case, json_encode(['gender' => $gender], JSON_THROW_ON_ERROR));

    expect($result['passed'])->toBeTrue()->and($result['details']['gender'])->toBe($gender);
})->with([
    'řemeslnice' => ['account-gender-woman', 'female'],
    'řemeslník s titulem' => ['account-gender-man-with-title', 'male'],
    'jméno pro muže i ženy' => ['account-gender-unclear', 'unknown'],
]);

it('špatný rod případ shodí a report ho jmenuje', function () {
    $result = genderCase('account-gender-unclear', '{"gender":"male"}');

    expect($result['passed'])->toBeFalse()->and($result['failures'])->toBe(['gender: „male“, čekáno unknown']);
});

it('odpověď mimo tvar případ shodí', function () {
    $result = genderCase('account-gender-woman', '{"gender":"other"}');

    expect($result['passed'])->toBeFalse()->and($result['failures'][0])->toStartWith('volání selhalo: Odpověď neodpovídá schématu');
});
