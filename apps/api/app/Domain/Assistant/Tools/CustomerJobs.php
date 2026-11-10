<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;

/**
 * Zakázky zákazníka tahu pro model (#345 G5, část 4c): jediný tvar zakázky (`id`, `title`,
 * `status`, `has_address`) pro čtecí nástroje subjektu `list_open_jobs` a `get_job_status`, aby
 * model viděl zakázku v obou stejně a `id` mohl poslat dalšímu nástroji. Kontext tahu (vrstva 5) zakázky nenese:
 * model je čte jen nástrojem (zakladatel 4. 11. 2026: „Zakázky jen nástrojem“). Čte ve firmě
 * z `CompanyContext::run()` volajícího (RLS).
 *
 * `has_address` říká jen, jestli zakázka má místo realizace (#866), aby se Bára na adresu neptala
 * podruhé; adresu samu tvar nenese.
 */
final readonly class CustomerJobs
{
    /** Začátek odmítnutí zakázky, která mezi otevřenými zakázkami zákazníka není ({@see self::openId()}). */
    public const string NOT_OPEN = 'Zakázka není mezi otevřenými zakázkami zákazníka z místnosti.';

    public function __construct(private JobLookup $jobs) {}

    /**
     * Otevřené zakázky zákazníka, od nejstarší; v místnosti bez člověka (`null`) žádné.
     *
     * @return list<array{id: string, title: string, status: string, has_address: bool}>
     */
    public function open(?string $personId): array
    {
        return $personId === null ? [] : array_map(self::facts(...), $this->jobs->forPerson($personId));
    }

    /**
     * `job_id` od modelu jako ID otevřené zakázky zákazníka, nebo `null`, když mezi jeho otevřenými
     * není (cizí, uzavřená, neexistující). Zápisové nástroje subjektu tím ověřují zakázku, kterou
     * Bára vybrala; proč ji odmítly, říká každý svým textem za {@see self::NOT_OPEN}.
     */
    public function openId(string $personId, string $jobId): ?string
    {
        $id = strtolower($jobId);
        $open = array_map(fn (Job $job) => $job->id, $this->jobs->forPerson($personId));

        return in_array($id, $open, true) ? $id : null;
    }

    /** @return array{id: string, title: string, status: string, has_address: bool} */
    public static function facts(Job $job): array
    {
        return ['id' => $job->id, 'title' => $job->title, 'status' => $job->status->value, 'has_address' => $job->site() !== null];
    }
}
