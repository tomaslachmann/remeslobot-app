<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;

/**
 * Odpojí kontaktní osobu od zakázky. Když u zakázky není, nic se nezmění a verze zůstane.
 */
final readonly class RemoveJobContact implements Action
{
    public function __construct(
        public string $jobId,
        public string $personId,
    ) {}

    public function handle(ActionContext $context): array
    {
        $job = LockedAggregate::find(Job::class, $this->jobId);

        return JobRecords::removeContact($context, $job, $this->personId);
    }
}
