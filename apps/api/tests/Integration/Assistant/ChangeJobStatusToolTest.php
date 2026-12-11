<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ChangeJobStatus\ChangeJobStatusTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;

/*
 * Stav zakázky z věty řemeslníka `change_job_status` (#1574, story #55 UC-4): Bára stav změní rovnou, bez karty,
 * s krokem v deníku; zákazníkovi nic neodchází. Uzavřenou zakázku vrátí do stavu před uzavřením a v deníku zůstane
 * obojí; omylem založenou uzavře s důvodem `created_by_mistake` a v přihrádce Hotové se schová. Model je falešný;
 * tabulka chování z ticketu je tu řádek po řádku. Zakázka scény je poptávka zákazníka scény.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    BlindFake::knows($this->scene->jobId, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
});

afterEach(fn () => Turns::repairInserts());

/** Věta řemeslníka `$said`, na kterou Bára zavolá `change_job_status` s `$input` nad zakázkou scény. */
function changeJobStatusTurn(Appointments $scene, string $said, array $input, string $id = 'call_status'): FakeModel
{
    return TradesmanTurns::ask($scene, $said, [
        Reply::withToolCall(ChangeJobStatusTool::NAME, ['job_id' => "jobs/{$scene->jobId}", 'close_reason' => null, 'note' => null, ...$input], id: $id),
        Reply::withText('Hotovo.'),
    ]);
}

/** Počet kroků „udělal“ za změnu stavu zakázky v deníku firmy scény. */
function changeJobStatusSteps(Appointments $scene): int
{
    return CompanyContext::run($scene->company->id, fn () => AssistantStep::query()->where('result->change', 'job_status_changed')->count());
}

it('„Novák padlo, moc drahý“: poptávka je rovnou ztracená s důvodem cena a poznámkou, krok v deníku, nic neodešlo', function () {
    $scene = $this->scene;

    $model = changeJobStatusTurn($scene, 'Novák padlo, moc drahý.', ['status' => 'lost', 'close_reason' => 'price', 'note' => 'konkurence levnější']);
    $job = Jobs::load($scene->company, $scene->jobId);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(ChangeJobStatusTool::CHANGED, 'enquiry', 'lost'), false])
        ->and($job->status)->toBe(JobStatus::Lost)
        ->and($job->close_reason)->toBe(CloseReason::Price)
        ->and($job->close_note)->toBe('konkurence levnější')
        ->and($job->status_overridden)->toBeTrue()
        ->and(array_column(Jobs::events($scene->company, 'job.status_changed'), 'payload'))->toEqual([['previous_status' => 'enquiry', 'status' => 'lost', 'overridden' => true, 'close_reason' => 'price']])
        ->and(changeJobStatusSteps($scene))->toBe(1)
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

it('„Horáková to zrušila“ u domluvené zakázky je zrušeno s důvodem zákazníka; „u Nováka hotovo“ je dokončeno', function (JobStatus $before, array $input, JobStatus $after, ?CloseReason $reason) {
    $scene = $this->scene;
    Jobs::run($scene->company, new OverrideJobStatus($scene->jobId, $before, 1));

    $model = changeJobStatusTurn($scene, 'Mění se stav.', $input);
    $job = Jobs::load($scene->company, $scene->jobId);

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and($job->status)->toBe($after)
        ->and($job->close_reason)->toBe($reason)
        ->and(changeJobStatusSteps($scene))->toBe(1);
})->with([
    'zrušeno po domluvě' => [JobStatus::Agreed, ['status' => 'cancelled', 'close_reason' => 'customer_cancelled'], JobStatus::Cancelled, CloseReason::CustomerCancelled],
    'hotovo' => [JobStatus::InProgress, ['status' => 'completed'], JobStatus::Completed, null],
]);

it('„zruš Nováka“ u poptávky: přechod neprojde, model dostane důvod a stav i deník zůstanou', function () {
    $scene = $this->scene;

    $model = changeJobStatusTurn($scene, 'Zruš Nováka.', ['status' => 'cancelled', 'close_reason' => 'customer_cancelled']);
    [$text, $error] = ReplyTurns::results($model)[0];

    expect($error)->toBeTrue()
        ->and($text)->toStartWith('Stav se nezměnil: Tenhle přechod stavu zakázky není povolený.')
        ->and($text)->toContain('status_transition_not_allowed')
        ->and(Jobs::load($scene->company, $scene->jobId)->status)->toBe(JobStatus::Enquiry)
        ->and(changeJobStatusSteps($scene))->toBe(0);
});

it('„to bylo omylem, Novák ještě běží“: uzavřená zakázka se vrátí do stavu před uzavřením a v deníku zůstane obojí', function () {
    $scene = $this->scene;
    Jobs::run($scene->company, new OverrideJobStatus($scene->jobId, JobStatus::Quoted, 1));

    changeJobStatusTurn($scene, 'Novák padlo.', ['status' => 'lost', 'close_reason' => 'customer_rejected'], 'call_lost');
    $model = changeJobStatusTurn($scene, 'To bylo omylem, Novák ještě běží.', ['status' => ChangeJobStatusTool::REOPEN], 'call_reopen');
    $job = Jobs::load($scene->company, $scene->jobId);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(ChangeJobStatusTool::CHANGED, 'lost', 'quoted'), false])
        ->and($job->status)->toBe(JobStatus::Quoted)
        ->and($job->close_reason)->toBeNull()
        ->and(array_column(array_column(Jobs::events($scene->company, 'job.status_changed'), 'payload'), 'status'))->toBe(['quoted', 'lost', 'quoted'])
        ->and(changeJobStatusSteps($scene))->toBe(2);
});

it('reopen u otevřené zakázky nic nezmění a model dostane, co poslat místo toho', function () {
    $scene = $this->scene;

    $model = changeJobStatusTurn($scene, 'Vrať Nováka.', ['status' => ChangeJobStatusTool::REOPEN]);

    expect(ReplyTurns::results($model)[0])->toBe([ChangeJobStatusTool::NOT_REOPENABLE, true])
        ->and(Jobs::load($scene->company, $scene->jobId)->status)->toBe(JobStatus::Enquiry)
        ->and(changeJobStatusSteps($scene))->toBe(0);
});

it('„Novák je omylem, nezakládej“: zakázka se nesmaže, uzavře se s důvodem created_by_mistake a v přihrádce Hotové se schová', function () {
    $scene = $this->scene;

    changeJobStatusTurn($scene, 'Novák je omylem, nezakládej.', ['status' => 'lost', 'close_reason' => 'created_by_mistake']);
    $closed = RecordTools::body(RecordTools::ask($scene, ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => ['state' => 'closed']])['text']);
    $lost = RecordTools::body(RecordTools::ask($scene, ListRecordsTool::NAME, ['kind' => 'jobs', 'filters' => ['status' => 'lost']])['text']);

    expect(Jobs::load($scene->company, $scene->jobId)->close_reason)->toBe(CloseReason::CreatedByMistake)
        ->and($closed['items'])->toBe([])
        ->and(array_column($lost['items'], 'address'))->toBe(["jobs/{$scene->jobId}"]);
});

it('neznámá zakázka nic nezmění', function () {
    $scene = $this->scene;
    $unknown = '01a1f000-0000-7000-8000-0000000015a4';
    BlindFake::knows($unknown, 'schválně zakázka, která není: test hlídá odmítnutí');

    $model = TradesmanTurns::ask($scene, 'Novák padlo.', [
        Reply::withToolCall(ChangeJobStatusTool::NAME, ['job_id' => $unknown, 'status' => 'lost', 'close_reason' => 'price', 'note' => null], id: 'call_status'),
        Reply::withText('Takovou nemáš.'),
    ]);

    expect(ReplyTurns::results($model)[0])->toBe([ChangeJobStatusTool::UNKNOWN_JOB, true])
        ->and(Jobs::load($scene->company, $scene->jobId)->status)->toBe(JobStatus::Enquiry);
});
