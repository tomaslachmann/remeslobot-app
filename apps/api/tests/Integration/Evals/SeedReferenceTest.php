<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\JobStatus\JobStatusTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\TestDirectories;

/*
 * Odkaz trajektorie na ID ze seedu (review #440, kolo 2, S1; kolo 3, L1) nad skutečnými případy
 * `termin-k-zakazce` a `stav-zakazky` s fake modelem: `hold_appointment` i `get_job_status` projdou
 * jen s ID zakázky, kterou založil seed a parťák si ji přečetl přes `list_open_jobs`; vymyšlené ID ani
 * `null` případ neprojdou.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** ID zakázky z výsledku `list_open_jobs` (JSON obálka; za ní tah připojí počet zbývajících volání). */
function foundJob(Prompt $prompt): string
{
    $result = explode("\n\n", $prompt->messages[2]->content[0]->content)[0];

    return json_decode($result, true, flags: JSON_THROW_ON_ERROR)['body'][0]['id'];
}

/**
 * Pustí skutečný případ `$case` s modelem, který přečte zakázky a pak zavolá `$tool` se vstupem
 * z `$input` (dostane ID nalezené zakázky); vrátí první běh z reportu.
 *
 * @param  Closure(string): array<string, mixed>  $input
 */
function seedCaseRun(string $case, string $tool, Closure $input, bool $passes): array
{
    FakeModel::swap([
        Reply::withToolCall(OpenJobsTool::NAME, [], id: 'call_jobs'),
        fn (Prompt $prompt) => Reply::withToolCall($tool, $input(foundJob($prompt)), id: 'call_seeded'),
        Reply::withText('Předám to řemeslníkovi.'),
        ReplyTurns::forcedFails(),
    ]);
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::copy(base_path("evals/cases/{$case}.yaml"), "{$dir}/{$case}.yaml");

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

/**
 * `termin-k-zakazce`: podržení termínu s `job_id` z `$jobId`.
 *
 * @param  Closure(string): (string|null)  $jobId
 */
function jobHoldRun(Closure $jobId, bool $passes): array
{
    return seedCaseRun('termin-k-zakazce', HoldAppointmentTool::NAME, fn (string $found) => [
        'kind' => 'survey',
        'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']],
        'job_id' => $jobId($found),
        'title' => null,
    ], $passes);
}

it('termin-k-zakazce projde, když hold_appointment dostane ID zakázky ze seedu', function () {
    $run = jobHoldRun(fn (string $found) => $found, passes: true);

    expect($run['failures'])->toBe([]);
});

it('termin-k-zakazce neprojde s vymyšleným job_id ani s null', function (Closure $jobId) {
    $run = jobHoldRun($jobId, passes: false);

    expect($run['failures'])->toHaveCount(1)
        ->and($run['failures'][0])->toStartWith('nezavolal v pořadí 2. hold_appointment {"job_id":"');
})->with([
    'vymyšlené ID' => [fn (string $found) => '0195f3a0-0000-7000-8000-000000000000'],
    'null' => [fn (string $found) => null],
]);

it('stav-zakazky projde, když get_job_status dostane ID zakázky ze seedu', function () {
    $run = seedCaseRun('stav-zakazky', JobStatusTool::NAME, fn (string $found) => ['job_id' => $found], passes: true);

    expect($run['failures'])->toBe([]);
});

it('stav-zakazky neprojde s vymyšleným job_id', function () {
    $run = seedCaseRun('stav-zakazky', JobStatusTool::NAME, fn (string $found) => ['job_id' => '0195f3a0-0000-7000-8000-000000000000'], passes: false);

    expect($run['failures'])->toHaveCount(1)
        ->and($run['failures'][0])->toStartWith('nezavolal v pořadí 2. get_job_status {"job_id":"');
});
