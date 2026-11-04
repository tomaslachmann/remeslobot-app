<?php

namespace App\Domain\Jobs;

use Illuminate\Support\Str;

/**
 * Čtení zakázek pro tah (#29): když zpráva přišla do místnosti člověka, tah potřebuje
 * vědět, o kterých otevřených zakázkách ten člověk je. Místnost se tím dohledá vždy
 * aktuálně podle člověka; `room_messages.job_id` řekne, o které zakázce zpráva mluví.
 */
final readonly class JobLookup
{
    public function __construct(private JobStatusPolicy $policy) {}

    /**
     * Otevřené zakázky člověka ve firmě z `CompanyContext::run()`, od nejstarší.
     *
     * @return list<Job>
     */
    public function forPerson(string $personId): array
    {
        if (! Str::isUuid($personId)) {
            return [];
        }

        return array_values(Job::query()
            ->where('customer_person_id', $personId)
            ->whereIn('status', array_map(fn (JobStatus $status) => $status->value, $this->policy->openStatuses()))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * Zakázka člověka (i uzavřená) ve firmě z `CompanyContext::run()`, nebo `null`, když taková
     * není nebo patří jinému člověku: čtení za zákazníka nikdy neprozradí cizí zakázku.
     */
    public function ofPerson(string $personId, string $jobId): ?Job
    {
        if (! Str::isUuid($personId) || ! Str::isUuid($jobId)) {
            return null;
        }

        return Job::query()->whereKey($jobId)->where('customer_person_id', $personId)->first();
    }
}
