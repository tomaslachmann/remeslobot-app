<?php

use App\Domain\Actions\Outcome;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Firmy;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Stav zakázky (ADR 0014): automatický přechod jen dopředu podle JobStatusPolicy, koncový
 * stav se nemění, ruční přepis se zapíše a pozdější automatický přechod ho přebije.
 */

it('projde poptávku až do dokončení po povolených přechodech a zapíše každý stav', function () {
    [$a] = Firmy::dve();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $version = 1;

    foreach ([JobStatus::Quoted, JobStatus::Agreed, JobStatus::InProgress, JobStatus::Completed] as $status) {
        $result = Jobs::run($a, new AdvanceJobStatus($jobId, $status, $version));

        expect($result->outcome)->toBe(Outcome::Ok)
            ->and($result->data['version'])->toBe($version + 1)
            ->and($result->data['overridden'])->toBeFalse();
        $version = (int) $result->data['version'];
    }

    $job = Jobs::load($a, $jobId);
    $events = Jobs::events($a);

    expect($job->status)->toBe(JobStatus::Completed)
        ->and($job->status_overridden)->toBeFalse()
        ->and($job->version)->toBe(5)
        ->and(array_column($events, 'type'))->toBe(['job.created', 'job.status_changed', 'job.status_changed', 'job.status_changed', 'job.status_changed'])
        ->and(array_column(array_column($events, 'payload'), 'status'))->toBe(['enquiry', 'quoted', 'agreed', 'in_progress', 'completed'])
        ->and(array_map(fn (array $event) => $event['payload']['overridden'] ?? null, $events))->toBe([null, false, false, false, false]);
});

it('přechod proti politice odmítne a stav ani verzi nezmění', function () {
    [$a] = Firmy::dve();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));

    $result = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::InProgress, 1));

    $job = Jobs::load($a, $jobId);
    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('status_transition_not_allowed')
        ->and($result->data['from'])->toBe('enquiry')
        ->and($result->data['to'])->toBe('in_progress')
        ->and($job->status)->toBe(JobStatus::Enquiry)
        ->and($job->version)->toBe(1)
        ->and(Jobs::events($a))->toHaveCount(1);
});

it('koncový stav se nedá změnit ani ručním přepsáním', function () {
    [$a] = Firmy::dve();
    $customer = People::create($a, 'Jan Novák', '777123456');
    $jobId = Jobs::create($a, $customer);
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Quoted, 1));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Agreed, 2));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::InProgress, 3));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Completed, 4));

    $advance = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Lost, 5, CloseReason::Other));
    $override = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Enquiry, 5));

    expect($advance->outcome)->toBe(Outcome::Rejected)
        ->and($advance->data['code'])->toBe('status_final')
        ->and($override->outcome)->toBe(Outcome::Rejected)
        ->and($override->data['code'])->toBe('status_final')
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Completed)
        ->and(Jobs::load($a, $jobId)->version)->toBe(5);
});

it('ruční přepsání zapíše status_overridden a událost; další automatický přechod ho přebije', function () {
    [$a] = Firmy::dve();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));

    $override = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Agreed, 1));

    expect($override->outcome)->toBe(Outcome::Ok)
        ->and($override->data['overridden'])->toBeTrue()
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Agreed)
        ->and(Jobs::load($a, $jobId)->status_overridden)->toBeTrue()
        ->and(Jobs::load($a, $jobId)->version)->toBe(2);

    $overriddenEvent = Jobs::events($a)[1];
    expect($overriddenEvent['payload'])->toMatchArray([
        'previous_status' => 'enquiry',
        'status' => 'agreed',
        'overridden' => true,
    ]);

    $advance = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::InProgress, 2));

    expect($advance->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $jobId)->status_overridden)->toBeFalse()
        ->and(Jobs::events($a)[2]['payload']['overridden'])->toBeFalse();
});

it('ruční přepsání smí i stav dozadu, pozdější automatický přechod z něj jde znovu vpřed', function () {
    [$a] = Firmy::dve();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Quoted, 1));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Agreed, 2));

    $back = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Enquiry, 3));

    expect($back->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Enquiry)
        ->and(Jobs::load($a, $jobId)->status_overridden)->toBeTrue();

    $forward = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Quoted, 4));

    expect(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Quoted)
        ->and(Jobs::load($a, $jobId)->status_overridden)->toBeFalse()
        ->and($forward->outcome)->toBe(Outcome::Ok);
});

it('ztracená a zrušená zakázka chtějí důvod; dokončená ho nemá', function () {
    [$a] = Firmy::dve();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $lostJob = Jobs::create($a, $customer);
    $withoutReason = Jobs::run($a, new AdvanceJobStatus($lostJob, JobStatus::Lost, 1));
    $withReason = Jobs::run($a, new AdvanceJobStatus($lostJob, JobStatus::Lost, 1, CloseReason::Price, 'Drahé'));

    $job = Jobs::load($a, $lostJob);
    expect($withoutReason->outcome)->toBe(Outcome::Rejected)
        ->and($withoutReason->data['code'])->toBe('close_reason_required')
        ->and($withReason->outcome)->toBe(Outcome::Ok)
        ->and($job->status)->toBe(JobStatus::Lost)
        ->and($job->close_reason)->toBe(CloseReason::Price)
        ->and($job->close_note)->toBe('Drahé')
        ->and(Jobs::events($a)[1]['payload']['close_reason'])->toBe('price');

    $cancelJob = Jobs::create($a, $customer);
    Jobs::run($a, new AdvanceJobStatus($cancelJob, JobStatus::Quoted, 1));
    Jobs::run($a, new AdvanceJobStatus($cancelJob, JobStatus::Agreed, 2));
    $cancelWithout = Jobs::run($a, new AdvanceJobStatus($cancelJob, JobStatus::Cancelled, 3));
    $cancelWith = Jobs::run($a, new AdvanceJobStatus($cancelJob, JobStatus::Cancelled, 3, CloseReason::CompanyCancelled));

    expect($cancelWithout->outcome)->toBe(Outcome::Rejected)
        ->and($cancelWith->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $cancelJob)->close_reason)->toBe(CloseReason::CompanyCancelled);

    $completedJob = Jobs::create($a, $customer);
    Jobs::run($a, new AdvanceJobStatus($completedJob, JobStatus::Quoted, 1));
    Jobs::run($a, new AdvanceJobStatus($completedJob, JobStatus::Agreed, 2));
    Jobs::run($a, new AdvanceJobStatus($completedJob, JobStatus::InProgress, 3));
    $completed = Jobs::run($a, new AdvanceJobStatus($completedJob, JobStatus::Completed, 4, CloseReason::Other));

    expect($completed->outcome)->toBe(Outcome::Rejected)
        ->and($completed->data['code'])->toBe('close_reason_not_allowed');
});

it('přepsání na stejný stav odmítne', function () {
    [$a] = Firmy::dve();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));

    $result = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Enquiry, 1));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('status_unchanged')
        ->and(Jobs::load($a, $jobId)->version)->toBe(1);
});

it('příkaz se starší verzí vrátí konflikt a nic nezapíše', function () {
    [$a] = Firmy::dve();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));

    $result = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Quoted, 99));

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Enquiry)
        ->and(Jobs::load($a, $jobId)->version)->toBe(1);
});

it('ID zakázky, které není UUID, je 404, ne chyba databáze', function () {
    [$a] = Firmy::dve();

    expect(fn () => Jobs::run($a, new AdvanceJobStatus('neni-uuid', JobStatus::Quoted, 1)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Jobs::run($a, new OverrideJobStatus('', JobStatus::Agreed, 1)))->toThrow(ModelNotFoundException::class);
});
