<?php

namespace App\Domain\Files\Subjects\Job;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Files\Subjects\FileSubject;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use Illuminate\Contracts\Database\Query\Builder;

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

    public function idsOfJob(string $jobId): Builder
    {
        return Job::query()->whereKey($jobId)->select('id');
    }

    public function customerId(string $id): string
    {
        return JobCustomer::of($id);
    }
}
