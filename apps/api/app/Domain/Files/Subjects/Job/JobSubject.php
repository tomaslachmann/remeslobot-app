<?php

namespace App\Domain\Files\Subjects\Job;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Files\Subjects\FileSubject;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;

final class JobSubject implements FileSubject
{
    public function name(): string
    {
        return 'job';
    }

    public function exists(string $id): bool
    {
        return AggregateLookup::exists(Job::class, $id);
    }

    public function jobId(string $id): string
    {
        return $id;
    }

    /** @return list<string> */
    public function idsOfJob(string $jobId): array
    {
        return [$jobId];
    }

    public function customerId(string $id): string
    {
        return JobCustomer::of($id);
    }
}
