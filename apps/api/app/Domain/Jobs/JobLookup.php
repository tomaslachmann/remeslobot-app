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
}
