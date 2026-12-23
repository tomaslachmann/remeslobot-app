<?php

namespace App\Domain\Files\Subjects\Job;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Files\Subjects\ErasedWithPerson;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Query\Builder as FilesQuery;

final class JobSubject implements ErasedWithPerson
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

    /** TODO(#1569): nepoužitý podpis u zakázky přepsané na jiného zákazníka; po #2325 brát zakázky přes `JobTenures`. */
    public function whereErased(FilesQuery $files, array $personIds): void
    {
        $files->whereIn('subject_id', Job::query()->whereIn('customer_person_id', $personIds)->select('id'));
    }

    /** U zakázky leží i doklady o ní (PDF odeslané nabídky, podepsaného protokolu, jeho podpis): ty drží jejich třída. */
    public function keptByRetention(): bool
    {
        return true;
    }
}
