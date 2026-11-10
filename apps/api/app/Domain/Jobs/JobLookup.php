<?php

namespace App\Domain\Jobs;

use Illuminate\Database\Eloquent\Builder;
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
     * Zakázky místnosti pro zúžení historie (#183), od nejnovější: všechny zakázky člověka
     * místnosti (i uzavřené) a zakázky, o kterých se v místnosti mluvilo (`$jobIds`, třeba když
     * za zákazníka píše kontaktní osoba). Čte ve firmě z `CompanyContext::run()`.
     *
     * @param  list<string>  $jobIds
     * @return list<Job>
     */
    public function inRoom(?string $personId, array $jobIds): array
    {
        $personIds = $personId !== null && Str::isUuid($personId) ? [$personId] : [];
        $jobIds = array_values(array_filter($jobIds, fn (string $id) => Str::isUuid($id)));

        return array_values(Job::query()
            ->where(fn (Builder $query) => $query->whereIn('customer_person_id', $personIds)->orWhereIn('id', $jobIds))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->all());
    }

    /**
     * Poptávky zákazníků `$personIds`, které už mají místo realizace, od nejstarší: pro kartu návrhu,
     * na které řemeslník o zákazníkovi rozhoduje (#867). Čte ve firmě z `CompanyContext::run()`.
     *
     * @param  array<array-key, string>  $personIds
     * @return array<string, list<Job>> podle ID zákazníka; zákazník bez takové poptávky chybí
     */
    public function enquiriesWithSite(array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter($personIds, fn (string $id) => Str::isUuid($id))));
        if ($personIds === []) {
            return [];
        }
        $jobs = Job::query()
            ->whereIn('customer_person_id', $personIds)
            ->where('status', JobStatus::Enquiry->value)
            ->whereNotNull('job_site_address')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $found = [];
        foreach ($jobs as $job) {
            if ($job->site() !== null) {
                $found[$job->customer_person_id][] = $job;
            }
        }

        return $found;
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
