<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\ListJobs\ListJobsTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\TestDirectories;

/*
 * Odkaz trajektorie na ID ze seedu (review #440, kolo 2, S1; kolo 3, L1) nad skutečným případem
 * `customer-appointment-for-job` s fake modelem: `create_appointment` projde jen s ID zakázky, kterou založil seed
 * a parťák si ji přečetl přes `list_jobs`; vymyšlené ID ani `null` případ neprojdou. Měří se jen
 * trajektorie: ostatní kontroly případu (počet zakázek, soudce) fake model nesplní a o odkazu na seed
 * nic neříkají (#746). `customer-job-status` od #746 povinný nástroj nemá, hlídá výsledek.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** ID zakázky z výsledku `list_jobs` (JSON obálka; za ní tah připojí počet zbývajících volání). */
function foundJob(Prompt $prompt): string
{
    $result = explode("\n\n", $prompt->messages[2]->content[0]->content)[0];

    return json_decode($result, true, flags: JSON_THROW_ON_ERROR)['body']['jobs'][0]['id'];
}

/**
 * Pustí skutečný případ `$case` s modelem, který přečte zakázky a pak zavolá `$tool` se vstupem
 * z `$input` (dostane ID nalezené zakázky); vrátí selhání trajektorie prvního běhu z reportu.
 *
 * @param  Closure(string): array<string, mixed>  $input
 * @return list<string>
 */
function seedCaseRun(string $case, string $tool, Closure $input): array
{
    FakeModel::swap([
        Reply::withToolCall(ListJobsTool::NAME, [], id: 'call_jobs'),
        fn (Prompt $prompt) => Reply::withToolCall($tool, $input(foundJob($prompt)), id: 'call_seeded'),
        Reply::withText('Předám to řemeslníkovi.'),
        ReplyTurns::forcedFails(),
    ]);
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::copy(base_path("evals/cases/{$case}.yaml"), "{$dir}/{$case}.yaml");

    try {
        // Příkaz běží hned, dokud složka s případem existuje.
        test()->artisan('evals:run', ['--path' => $dir])->run();
    } finally {
        File::deleteDirectory($dir);
    }

    $run = EvalRuns::report(test()->reports)['cases'][0]['results'][0];
    // Běh doběhl až ke kontrolám: bez toho by prázdný výčet nic neznamenal.
    expect($run['details']['tools_called'] ?? [])->toContain($tool);

    return array_values(array_filter(
        $run['failures'],
        // Jen selhání trajektorie. `Trajectory::failures()` texty skládá na místě a konstanty nemá, proto pevný
        // výčet; nový druh selhání trajektorie sem patří taky (review #1105, L5).
        fn (string $failure) => array_any(['nezavolal ', 'zavolal zakázaný ', 'volal nástroje '], fn (string $prefix) => str_starts_with($failure, $prefix)),
    ));
}

/**
 * `customer-appointment-for-job`: podržení termínu s `job_id` z `$jobId`.
 *
 * @param  Closure(string): (string|null)  $jobId
 * @return list<string>
 */
function jobHoldRun(Closure $jobId): array
{
    return seedCaseRun('customer-appointment-for-job', CreateAppointmentTool::NAME, fn (string $found) => [
        'kind' => 'survey',
        'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']],
        'job_id' => $jobId($found),
        'title' => null,
    ]);
}

it('customer-appointment-for-job projde, když create_appointment dostane ID zakázky ze seedu', function () {
    expect(jobHoldRun(fn (string $found) => $found))->toBe([]);
});

it('customer-appointment-for-job neprojde s vymyšleným job_id ani s null', function (Closure $jobId) {
    $failures = jobHoldRun($jobId);

    expect($failures)->toHaveCount(1)
        ->and($failures[0])->toStartWith('nezavolal create_appointment {"job_id":"');
})->with([
    'vymyšlené ID' => [function (string $found): string {
        BlindFake::knows($id = '0195f3a0-0000-7000-8000-000000000000', 'test chyby: vymyšlené job_id posílá fake schválně, případ s ním nemá projít');

        return $id;
    }],
    'null' => [fn (string $found) => null],
]);
