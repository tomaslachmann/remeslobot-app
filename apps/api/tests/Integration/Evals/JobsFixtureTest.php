<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\TestDirectories;

/*
 * Seed `fixtures.jobs` eval případu `turn` (#345, část 4c): zakázky lidí z `fixtures.people`
 * podle telefonu, aby parťák měl co číst čtecími nástroji subjektu.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Pustí `evals:run` nad jediným případem se seedem `$jobs`; vrátí první běh z reportu. */
function jobsCaseRun(string $jobs, bool $passes): array
{
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/a.yaml', "id: a\nkind: turn\ncompany: Hájek\nfixtures:\n  people:\n    - {name: Jana, phone: '+420777123456'}\n  jobs:\n{$jobs}  messages:\n    - {channel: sms, from: '+420777123456', body: 'Co u vás mám?'}\n"
        ."trajectory:\n  calls: [list_open_jobs]\noutcome:\n  database:\n    - {table: jobs, where: {title: Oprava kotle, status: enquiry}, count: 1}\n");

    try {
        // Příkaz běží hned (bez přiřazení), dokud složka s případem existuje.
        $passes
            ? test()->artisan('evals:run', ['--path' => $dir])->assertSuccessful()
            : test()->artisan('evals:run', ['--path' => $dir])->assertExitCode(1);
    } finally {
        File::deleteDirectory($dir);
    }

    return EvalRuns::report(test()->reports)['cases'][0]['results'][0];
}

it('zakázka ze seedu patří zákazníkovi z fixtures.people a parťák ji čte jako jeho otevřenou poptávku', function () {
    $model = FakeModel::swap([Reply::withToolCall(OpenJobsTool::NAME, [], id: 'call_jobs'), Reply::withText('Předám to.')]);

    $run = jobsCaseRun("    - {phone: '+420777123456', title: Oprava kotle}\n", passes: true);

    expect($run['failures'])->toBe([])
        ->and($model->prompts()[1]->messages[2]->content[0]->content)->toContain('"title":"Oprava kotle","status":"enquiry"');
});

it('zakázka zákazníka, kterého fixtures.people neznají, je chyba běhu dřív, než zavolá model', function () {
    $model = FakeModel::swap([]);

    $run = jobsCaseRun("    - {phone: '+420602111222', title: Oprava kotle}\n", passes: false);

    expect($run['failures'])->toBe(['běh spadl: RuntimeException: Zakázka z `fixtures.jobs` nemá zákazníka s telefonem +420602111222 z `fixtures.people`.'])
        ->and($model->prompts())->toBe([]);
});
