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
 * Automatický přechod stavu zakázky: jen dopředu podle {@see JobStatusPolicy}, nikdy
 * z koncového stavu. Ruční přepis stavu automatický přechod přebije a znovu nastaví
 * `status_overridden` na `false`.
 */
final readonly class AdvanceJobStatus implements Action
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
        self::assertVersion($job, $this->expectedVersion);

        $policy = new JobStatusPolicy;
        if ($policy->isTerminal($job->status)) {
            throw new Rejection('status_final', 'Uzavřená zakázka už nemění stav.');
        }
        if (! $policy->allows($job->status, $this->status)) {
            throw new Rejection('status_transition_not_allowed', 'Tenhle přechod stavu zakázky není povolený.', [
                'from' => $job->status->value,
                'to' => $this->status->value,
            ]);
        }

        return JobRecords::transition($context, $job, $this->status, false, $this->closeReason, $this->closeNote);
    }

    private static function assertVersion(Job $job, int $expected): void
    {
        if ($job->version !== $expected) {
            throw new ConflictException('Zakázka má jinou verzi.');
        }
    }
}
