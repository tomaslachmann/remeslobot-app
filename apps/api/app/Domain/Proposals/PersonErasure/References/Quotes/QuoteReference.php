<?php

namespace App\Domain\Proposals\PersonErasure\References\Quotes;

use App\Domain\Jobs\Job;
use App\Domain\Proposals\PersonErasure\References\ReferencesOfJobs;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;

/** Nabídky zakázek člověka a jejich revize: karty poslání, stažení a slevy nabídky nesou `quote_id`. */
final readonly class QuoteReference implements ReferencesOfJobs
{
    public function name(): string
    {
        return 'quote';
    }

    public function idsOfPersons(array $personIds): array
    {
        return $this->idsOfJobs(array_values(Job::query()->whereIn('customer_person_id', $personIds)->get(['id'])->map(fn (Job $job): string => $job->id)->all()));
    }

    public function idsOfJobs(array $jobIds): array
    {
        $quotes = Quote::query()->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();
        $revisions = QuoteRevision::query()->whereIn('quote_id', $quotes)->orderBy('id')->pluck('id')->all();

        /** @var list<string> */
        return [...$quotes, ...$revisions];
    }
}
