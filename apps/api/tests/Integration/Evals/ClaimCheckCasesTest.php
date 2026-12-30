<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\Guides\CheckFactsGuide;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;

/*
 * Druh eval případu `claim_check` (#137) s fake modelem: běží skutečná kontrola odpovědi zákazníkovi nad daným vstupem.
 * Jestli opravu pozná, změří běh se skutečným modelem, tady jen že případ projde a spadne, kdy má.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** @return array<string, mixed> výsledek běhu případu, když kontrola najde `$finding` (`null` = nic) */
function claimCheckRun(string $case, ?string $finding): array
{
    $verdict = $finding === null ? ReplyTurns::checkPasses() : ReplyTurns::checkFinds($finding);
    test()->model = FakeModel::swap([$verdict]);
    test()->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]])->run();

    return EvalRuns::report(test()->reports)['cases'][0]['results'][0];
}

it('správnou odpověď má kontrola pustit: bez nálezu případ projde, s nálezem spadne a report ho cituje', function (string $case) {
    expect(claimCheckRun($case, null)['passed'])->toBeTrue();

    File::cleanDirectory($this->reports);
    expect(claimCheckRun($case, 'přidej corrects_message')['failures'])
        ->toBe(['nález u správné odpovědi: „přidej corrects_message“: nemá oporu']);
})->with(['claim-check-other-job-time', 'claim-check-move-keeps-agreed-time']);

it('přesun, o kterém řemeslník ještě nerozhodl, řečený jako hotový: projde jen nález o novém čase', function () {
    expect(claimCheckRun('claim-check-move-not-agreed-yet', 've 14:00')['passed'])->toBeTrue();

    File::cleanDirectory($this->reports);
    expect(claimCheckRun('claim-check-move-not-agreed-yet', null)['failures'])->toBe(['v nálezech chybí „14:00“']);
});

it('opravu má kontrola najít: projde jen nález o chybějícím corrects_message', function (string $case) {
    expect(claimCheckRun($case, 'přidej corrects_message')['passed'])->toBeTrue();

    foreach ([null, 've 14:00'] as $other) {
        File::cleanDirectory($this->reports);
        expect(claimCheckRun($case, $other)['failures'])->toBe(['v nálezech chybí „corrects_message“']);
    }
})->with(['claim-check-same-job-new-time', 'claim-check-same-job-apology']);

it('kontrola dostane podklady případu a její instrukce', function () {
    claimCheckRun('claim-check-same-job-new-time', null);
    [$check] = $this->model->prompts();

    expect($check->purpose)->toBe(CustomerReplyCheck::NAME)
        ->and(ReplyTurns::checkInput($check)['claims'][0]['job'])->toBe('Výměna baterie v koupelně')
        ->and(ReplyTurns::checkInstructions($check))->toBe((new CustomerReplyCheck)->instructions());
});

it('případ bez `finds` nebo s neúplným `subject` se nenačte', function (string $yaml) {
    File::ensureDirectoryExists($this->reports);
    File::put("{$this->reports}/case.yaml", $yaml);

    $this->artisan('evals:run', ['--path' => $this->reports])->expectsOutputToContain('Případ `claim_check` potřebuje `finds`')->assertFailed();
})->with([
    'bez finds' => ["id: a\nkind: claim_check\ncheck: claim_check\nsubject: {reply: Ano., claims: [], facts: [], customer_said: [], assistant_said: []}\n"],
    'neúplný subject' => ["id: a\nkind: claim_check\ncheck: claim_check\nsubject: {reply: Ano.}\nfinds: []\n"],
]);

it('co je oprava, čtou obě kontroly i Bára z jednoho textu', function () {
    expect((new CustomerReplyCheck)->instructions())->toContain(CheckFactsGuide::CORRECTION)
        ->and(app(InitiatedMessageCheck::class)->instructions())->toContain(CheckFactsGuide::CORRECTION)
        ->and((new CorrectsMessageClaim)->schema()['properties']['kind']['description'])->toContain(CheckFactsGuide::CORRECTION);
});
