<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Evals\EvalRuns;

/*
 * Odkaz trajektorie na ID ze seedu (review #440, kolo 2, S1) nad skutečným případem
 * `termin-k-zakazce` s fake modelem: `hold_appointment` projde jen s ID zakázky, kterou založil
 * seed a parťák si ji přečetl přes `open_jobs`; vymyšlené ID ani `null` případ neprojdou.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/**
 * Pustí případ `termin-k-zakazce` s modelem, který přečte zakázky a podrží termín s `job_id`
 * z `$jobId` (dostane ID nalezené zakázky); vrátí první běh z reportu.
 *
 * @param  Closure(string): (string|null)  $jobId
 */
function jobHoldRun(Closure $jobId, bool $passes): array
{
    FakeModel::swap([
        Reply::withToolCall(OpenJobsTool::NAME, [], id: 'call_jobs'),
        function (Prompt $prompt) use ($jobId): Reply {
            // Výsledek `open_jobs` je JSON obálka; za ní tah připojí počet zbývajících volání.
            $result = explode("\n\n", $prompt->messages[2]->content[0]->content)[0];
            $found = json_decode($result, true, flags: JSON_THROW_ON_ERROR)['body'][0]['id'];

            return Reply::withToolCall(HoldAppointmentTool::NAME, [
                'kind' => 'survey',
                'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']],
                'job_id' => $jobId($found),
                'title' => null,
            ], id: 'call_hold');
        },
        Reply::withText('Předám to řemeslníkovi.'),
    ]);
    $dir = storage_path('framework/testing/cases-'.uniqid());
    File::ensureDirectoryExists($dir);
    File::copy(base_path('evals/cases/termin-k-zakazce.yaml'), $dir.'/termin-k-zakazce.yaml');

    try {
        // Příkaz běží hned (bez přiřazení), dokud složka s případem existuje.
        $passes
            ? test()->artisan('evals:run', ['--path' => $dir])->assertSuccessful()
            : test()->artisan('evals:run', ['--path' => $dir])->assertFailed();
    } finally {
        File::deleteDirectory($dir);
    }

    return EvalRuns::report(test()->reports)['cases'][0]['results'][0];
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
