<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Ruční přepsání stavu zakázky: člověk může nastavit i stav, který by automatický přechod
 * nedovolil (typicky oprava omylu dozadu). Co smí, rozhoduje {@see JobStatusPolicy::allowsOverride()}.
 * Přepis se zapíše do `status_overridden` a do události; pozdější automatický přechod
 * ho přebije. Verze se ověří dřív než pravidla: zastaralý příkaz je konflikt (ADR 0038).
 */
final readonly class OverrideJobStatus implements ConcernsCustomer, ConfirmUntilGranted, ExpectsVersion, WithoutArea
{
    public function __construct(
        public string $jobId,
        public JobStatus $status,
        public int $expectedVersion,
        public ?CloseReason $closeReason = null,
        public ?string $closeNote = null,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $job = LockedAggregate::find(Job::class, $this->jobId);
        AggregateVersion::expect($job, $this->expectedVersion);
        $policy = app(JobStatusPolicy::class);

        if (! $policy->allowsOverride($job->status, $this->status)) {
            throw $policy->refusal($job->status, $this->status);
        }

        return JobRecords::transition($context, $job, $this->status, true, $this->closeReason, $this->closeNote);
    }
}
