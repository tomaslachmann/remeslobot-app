<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Stav zakázky (ADR 0014): automatický přechod jde jen dopředu, ale přeskočení je povolené,
 * koncový stav se automaticky nemění a ručně jen zpátky do stavu před uzavřením (#1574), ruční přepis se zapíše a pozdější
 * automatický přechod ho přebije.
 */

it('projde poptávku až do dokončení po povolených přechodech a zapíše každý stav', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $version = 1;

    foreach ([JobStatus::Quoted, JobStatus::Agreed, JobStatus::InProgress, JobStatus::Completed] as $status) {
        $result = Jobs::run($a, new AdvanceJobStatus($jobId, $status));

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

it('přeskočení stavu je povolené: z poptávky rovnou do probíhá i z domluveno do dokončeno', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $skipJob = Jobs::create($a, $customer);
    $skip = Jobs::run($a, new AdvanceJobStatus($skipJob, JobStatus::InProgress));

    expect($skip->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $skipJob)->status)->toBe(JobStatus::InProgress);

    $shortJob = Jobs::create($a, $customer);
    Jobs::run($a, new AdvanceJobStatus($shortJob, JobStatus::Agreed));
    $completed = Jobs::run($a, new AdvanceJobStatus($shortJob, JobStatus::Completed));

    expect($completed->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $shortJob)->status)->toBe(JobStatus::Completed);
});

it('zpátečku a uzavření mimo pravidla politika odmítne', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Agreed));

    $back = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Enquiry));
    $lostTooEarly = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Lost));

    expect($back->outcome)->toBe(Outcome::Rejected)
        ->and($back->data['code'])->toBe('status_transition_not_allowed')
        ->and($lostTooEarly->outcome)->toBe(Outcome::Rejected)
        ->and($lostTooEarly->data['code'])->toBe('status_transition_not_allowed')
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Agreed)
        ->and(Jobs::load($a, $jobId)->version)->toBe(2);
});

it('uzavřená zakázka jde ručně jen zpátky do stavu před uzavřením; automaticky ani jinam se nemění (#1574)', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');
    $jobId = Jobs::create($a, $customer);
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Completed));

    $advance = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Lost, CloseReason::Other));
    $elsewhere = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Quoted, 2));

    expect($advance->outcome)->toBe(Outcome::Rejected)
        ->and($advance->data['code'])->toBe('status_final')
        ->and($elsewhere->outcome)->toBe(Outcome::Rejected)
        ->and($elsewhere->data)->toMatchArray(['code' => 'status_reopen_only', 'reopen_to' => 'enquiry'])
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Completed)
        ->and(Jobs::load($a, $jobId)->version)->toBe(2);

    $reopened = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Enquiry, 2));

    expect($reopened->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Enquiry)
        ->and(array_column(array_column(Jobs::events($a, 'job.status_changed'), 'payload'), 'status'))->toBe(['completed', 'enquiry']);
});

it('vrácení ztracené zakázky smaže důvod; zakázka založená rovnou uzavřená stav před uzavřením nemá', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');
    $lost = Jobs::create($a, $customer);
    Jobs::run($a, new AdvanceJobStatus($lost, JobStatus::Quoted));
    Jobs::run($a, new OverrideJobStatus($lost, JobStatus::Lost, 2, CloseReason::Price, 'Drahé'));
    $imported = Jobs::run($a, new CreateJob($customer, 'Stará kuchyň', status: JobStatus::Completed), actor: Actor::tradesman($a->id, (string) Str::uuid7()));

    $back = Jobs::run($a, new OverrideJobStatus($lost, JobStatus::Quoted, 3));
    $importedBack = Jobs::run($a, new OverrideJobStatus((string) $imported->data['job_id'], JobStatus::InProgress, 1));

    expect($back->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $lost)->only(['status', 'close_reason', 'close_note']))->toBe(['status' => JobStatus::Quoted, 'close_reason' => null, 'close_note' => null])
        ->and($importedBack->outcome)->toBe(Outcome::Rejected)
        ->and($importedBack->data['code'])->toBe('status_final');
});

it('omylem založená zakázka se uzavře s důvodem created_by_mistake ztracená i zrušená', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');
    $enquiry = Jobs::create($a, $customer);
    $agreed = Jobs::create($a, $customer, 'Podlaha');
    Jobs::run($a, new AdvanceJobStatus($agreed, JobStatus::Agreed));

    $lost = Jobs::run($a, new OverrideJobStatus($enquiry, JobStatus::Lost, 1, CloseReason::CreatedByMistake));
    $cancelled = Jobs::run($a, new OverrideJobStatus($agreed, JobStatus::Cancelled, 2, CloseReason::CreatedByMistake));

    expect([$lost->outcome, $cancelled->outcome])->toBe([Outcome::Ok, Outcome::Ok])
        ->and(Jobs::load($a, $enquiry)->close_reason)->toBe(CloseReason::CreatedByMistake)
        ->and(Jobs::load($a, $agreed)->close_reason)->toBe(CloseReason::CreatedByMistake);
});

it('ruční přepsání zapíše status_overridden a událost; další automatický přechod ho přebije', function () {
    [$a] = Companies::two();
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

    $advance = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::InProgress));

    expect($advance->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $jobId)->status_overridden)->toBeFalse()
        ->and(Jobs::events($a)[2]['payload']['overridden'])->toBeFalse();
});

it('ruční přepsání smí i stav dozadu, pozdější automatický přechod z něj jde znovu vpřed', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Quoted));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Agreed));

    $back = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Enquiry, 3));

    expect($back->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Enquiry)
        ->and(Jobs::load($a, $jobId)->status_overridden)->toBeTrue();

    $forward = Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Quoted));

    expect(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Quoted)
        ->and(Jobs::load($a, $jobId)->status_overridden)->toBeFalse()
        ->and($forward->outcome)->toBe(Outcome::Ok);
});

it('ztracená a zrušená zakázka chtějí důvod, který k danému stavu patří; dokončená důvod nemá', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');

    $lostJob = Jobs::create($a, $customer);
    $withoutReason = Jobs::run($a, new AdvanceJobStatus($lostJob, JobStatus::Lost));
    $wrongReason = Jobs::run($a, new AdvanceJobStatus($lostJob, JobStatus::Lost, CloseReason::CompanyCancelled));
    $withReason = Jobs::run($a, new AdvanceJobStatus($lostJob, JobStatus::Lost, CloseReason::Price, 'Drahé'));

    $job = Jobs::load($a, $lostJob);
    expect($withoutReason->outcome)->toBe(Outcome::Rejected)
        ->and($withoutReason->data['code'])->toBe('close_reason_required')
        ->and($wrongReason->outcome)->toBe(Outcome::Rejected)
        ->and($wrongReason->data['code'])->toBe('close_reason_not_allowed')
        ->and($withReason->outcome)->toBe(Outcome::Ok)
        ->and($job->status)->toBe(JobStatus::Lost)
        ->and($job->close_reason)->toBe(CloseReason::Price)
        ->and($job->close_note)->toBe('Drahé')
        ->and(Jobs::events($a)[1]['payload']['close_reason'])->toBe('price');

    $cancelJob = Jobs::create($a, $customer);
    Jobs::run($a, new AdvanceJobStatus($cancelJob, JobStatus::Agreed));
    $cancelWithout = Jobs::run($a, new AdvanceJobStatus($cancelJob, JobStatus::Cancelled));
    $cancelWith = Jobs::run($a, new AdvanceJobStatus($cancelJob, JobStatus::Cancelled, CloseReason::CompanyCancelled));

    expect($cancelWithout->outcome)->toBe(Outcome::Rejected)
        ->and($cancelWith->outcome)->toBe(Outcome::Ok)
        ->and(Jobs::load($a, $cancelJob)->close_reason)->toBe(CloseReason::CompanyCancelled);

    $completedJob = Jobs::create($a, $customer);
    $completed = Jobs::run($a, new AdvanceJobStatus($completedJob, JobStatus::Completed, CloseReason::Other));

    expect($completed->outcome)->toBe(Outcome::Rejected)
        ->and($completed->data['code'])->toBe('close_reason_not_allowed');
});

it('ruční přepis nesmí uzavřít zakázku, ke které se dané uzavření nehodí', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '777123456');
    $jobId = Jobs::create($a, $customer);

    $cancelled = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Cancelled, 1, CloseReason::CompanyCancelled));

    expect($cancelled->outcome)->toBe(Outcome::Rejected)
        ->and($cancelled->data['code'])->toBe('status_transition_not_allowed')
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Enquiry);

    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::InProgress));
    $lost = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Lost, 2, CloseReason::Price));

    expect($lost->outcome)->toBe(Outcome::Rejected)
        ->and($lost->data['code'])->toBe('status_transition_not_allowed');
});

it('přepsání na stejný stav odmítne', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));

    $result = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Enquiry, 1));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('status_unchanged')
        ->and(Jobs::load($a, $jobId)->version)->toBe(1);
});

it('ruční přepis se starší verzí vrátí konflikt a nic nezapíše, i na tentýž stav', function () {
    [$a] = Companies::two();
    $jobId = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    Jobs::run($a, new AdvanceJobStatus($jobId, JobStatus::Quoted));

    $result = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Agreed, 1));
    $sameStatus = Jobs::run($a, new OverrideJobStatus($jobId, JobStatus::Quoted, 1));

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and($sameStatus->outcome)->toBe(Outcome::Conflict)
        ->and(Jobs::load($a, $jobId)->status)->toBe(JobStatus::Quoted)
        ->and(Jobs::load($a, $jobId)->version)->toBe(2);
});

it('ID zakázky, které není UUID, je 404, ne chyba databáze', function () {
    [$a] = Companies::two();

    expect(fn () => Jobs::run($a, new AdvanceJobStatus('neni-uuid', JobStatus::Quoted)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Jobs::run($a, new OverrideJobStatus('', JobStatus::Agreed, 1)))->toThrow(ModelNotFoundException::class);
});
