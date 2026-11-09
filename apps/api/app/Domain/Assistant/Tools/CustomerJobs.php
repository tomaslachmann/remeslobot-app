<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;

/**
 * Zakázky zákazníka tahu pro model (#345 G5, část 4c): jediný tvar zakázky (`id`, `title`,
 * `status`) pro čtecí nástroje subjektu `list_open_jobs` a `get_job_status`, aby model viděl zakázku
 * v obou stejně a `id` mohl poslat dalšímu nástroji. Kontext tahu (vrstva 5) zakázky nenese:
 * model je čte jen nástrojem (zakladatel 4. 11. 2026: „Zakázky jen nástrojem“). Čte ve firmě
 * z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class CustomerJobs
{
    public function __construct(private JobLookup $jobs) {}

    /**
     * Otevřené zakázky zákazníka, od nejstarší; v místnosti bez člověka (`null`) žádné.
     *
     * @return list<array{id: string, title: string, status: string}>
     */
    public function open(?string $personId): array
    {
        return $personId === null ? [] : array_map(self::facts(...), $this->jobs->forPerson($personId));
    }

    /** @return array{id: string, title: string, status: string} */
    public static function facts(Job $job): array
    {
        return ['id' => $job->id, 'title' => $job->title, 'status' => $job->status->value];
    }
}
