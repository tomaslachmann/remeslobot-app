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

    /** Zakázka, která před výmazem přešla na jiného zákazníka, má jen soubory z doby, kdy byla vymazaného ({@see JobTenures}). */
    public function whereErased(FilesQuery $files, array $personIds): void
    {
        foreach (app(JobTenures::class)->ofPersons($personIds) as $tenure) {
            $files->orWhere(function (FilesQuery $theirs) use ($tenure): void {
                $theirs->whereIn('subject_id', $tenure->jobIds);
                foreach (['>' => $tenure->period->after, '<' => $tenure->period->until] as $side => $bound) {
                    if ($bound !== null) {
                        $theirs->where('id', $side, $bound);
                    }
                }
            });
        }
    }

    /** U zakázky leží i doklady o ní (PDF odeslané nabídky, podepsaného protokolu, jeho podpis): ty drží jejich třída. */
    public function keptByRetention(): bool
    {
        return true;
    }
}
