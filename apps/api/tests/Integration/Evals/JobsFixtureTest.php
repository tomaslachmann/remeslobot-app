<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;

/*
 * Seed `fixtures.jobs` eval případu `turn` (#345, část 4c): zakázky lidí z `fixtures.people`
 * podle telefonu, aby parťák měl co číst čtecími nástroji subjektu. Volitelná `address` je místo realizace (#48 krok 4b).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Pustí `evals:run` nad jediným případem se seedem `$jobs`; vrátí první běh z reportu. `$site` je čekané místo zakázky. */
function jobsCaseRun(string $jobs, bool $passes, string $site = '~'): array
{
    $yaml = "id: a\nkind: turn\ncompany: Hájek\nfixtures:\n  people:\n    - {name: Jana, phone: '+420777123456'}\n  jobs:\n{$jobs}  messages:\n    - {channel: sms, from: '+420777123456', body: 'Co u vás mám?'}\n"
        ."trajectory:\n  calls: [list_open_jobs]\noutcome:\n  database:\n    - {table: jobs, where: {title: Oprava kotle, status: enquiry, job_site_address: {$site}}, count: 1}\n";

    return EvalRuns::runCase(test()->reports, $yaml, $passes ? 0 : 1);
}

it('zakázka ze seedu patří zákazníkovi z fixtures.people a parťák ji čte jako jeho otevřenou poptávku', function () {
    $model = FakeModel::swap([Reply::withToolCall(OpenJobsTool::NAME, [], id: 'call_jobs'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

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

it('místo realizace ze seedu se zapíše k zakázce, bez adresy zůstane prázdné', function (string $job, string $site) {
    FakeModel::swap([Reply::withToolCall(OpenJobsTool::NAME, [], id: 'call_jobs'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    $run = jobsCaseRun($job, passes: true, site: $site);

    expect($run['failures'])->toBe([]);
})->with([
    's adresou' => ["    - {phone: '+420777123456', title: Oprava kotle, address: 'Lipová 12, Brno'}\n", "'Lipová 12, Brno'"],
    'bez adresy' => ["    - {phone: '+420777123456', title: Oprava kotle}\n", '~'],
]);
