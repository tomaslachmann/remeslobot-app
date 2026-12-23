<?php

namespace App\Domain\Files\Subjects\Job;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Files\Subjects\ErasedWithPerson;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenures;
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

    /** Ze zakázky, která změnila zákazníka, jen soubory z doby, kdy byla vymazaného ({@see JobTenures::strictlyOfPersons()}). */
    public function whereErased(FilesQuery $files, array $personIds): void
    {
        foreach (app(JobTenures::class)->strictlyOfPersons($personIds) as $tenure) {
            $files->orWhere(fn (FilesQuery $theirs) => $theirs->whereIn('subject_id', $tenure->jobIds)->whereRaw(...$tenure->period->condition()));
        }
    }

    /** U zakázky leží i doklady o ní (PDF odeslané nabídky, podepsaného protokolu, jeho podpis): ty drží jejich třída. */
    public function keptByRetention(): bool
    {
        return true;
    }
}
