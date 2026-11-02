<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Ruční přepsání stavu zakázky: člověk může nastavit i stav, který by automatický přechod
 * nedovolil (typicky oprava omylu dozadu), ale koncový stav se nemění. Přepis se zapíše
 * do `status_overridden` a do události; pozdější automatický přechod ho přebije.
 */
final readonly class OverrideJobStatus implements Action
{
    public function __construct(
        public string $jobId,
        public JobStatus $status,
        public int $expectedVersion,
        public ?CloseReason $closeReason = null,
        public ?string $closeNote = null,
    ) {}

    public function handle(ActionContext $context): array
    {
        $job = LockedAggregate::find(Job::class, $this->jobId);
        if ($job->version !== $this->expectedVersion) {
            throw new ConflictException('Zakázka má jinou verzi.');
        }

        $policy = new JobStatusPolicy;
        if ($policy->isTerminal($job->status)) {
            throw new Rejection('status_final', 'Uzavřená zakázka už nemění stav.');
        }
        if ($job->status === $this->status) {
            throw new Rejection('status_unchanged', 'Zakázka už tenhle stav má.');
        }

        return JobRecords::transition($context, $job, $this->status, true, $this->closeReason, $this->closeNote);
    }
}
