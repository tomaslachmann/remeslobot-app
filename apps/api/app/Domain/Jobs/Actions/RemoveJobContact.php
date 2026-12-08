<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Merge\UnmergedPerson;

/**
 * Odpojí kontaktní osobu od zakázky. Když u zakázky není, nic se nezmění a verze zůstane;
 * člověk z jiné firmy nebo ID, které není UUID, je 404 přes {@see AggregateLookup}. Sloučený člověk je
 * odmítnutí `person_merged`: kontakt mu sloučení převedlo na výsledného.
 */
final readonly class RemoveJobContact implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(
        public string $jobId,
        public string $personId,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // Člověk před zakázkou, ve stejném pořadí jako sloučení lidí.
        $person = UnmergedPerson::share($this->personId);
        $job = LockedAggregate::find(Job::class, $this->jobId);

        return JobRecords::removeContact($context, $job, $person->id);
    }
}
