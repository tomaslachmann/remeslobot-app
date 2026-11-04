<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;

/**
 * Odpojí kontaktní osobu od zakázky. Když u zakázky není, nic se nezmění a verze zůstane;
 * člověk z jiné firmy nebo ID, které není UUID, je 404 přes {@see AggregateLookup}.
 */
final readonly class RemoveJobContact implements Action, ConcernsCustomer, ConfirmUntilGranted
{
    public function __construct(
        public string $jobId,
        public string $personId,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    public function handle(ActionContext $context): array
    {
        $job = LockedAggregate::find(Job::class, $this->jobId);
        AggregateLookup::find(Person::class, $this->personId);

        return JobRecords::removeContact($context, $job, $this->personId);
    }
}
