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
 *
 * Zakázka, která čeká na kontrolu řemeslníka ({@see JobsUnderReview}, #738), tu do jeho rozhodnutí
 * není: Bára na ni nenaváže, jako by neexistovala.
 */
final readonly class CustomerJobs
{
    /** Začátek odmítnutí zakázky, která mezi otevřenými zakázkami zákazníka není ({@see self::openId()}). */
    public const string NOT_OPEN = 'Zakázka není mezi otevřenými zakázkami zákazníka z místnosti.';

    public function __construct(private JobLookup $jobs, private JobsUnderReview $reviews) {}

    /**
     * Otevřené zakázky zákazníka, od nejstarší; v místnosti bez člověka (`null`) žádné.
     *
     * @return list<array{id: string, title: string, status: string, has_address: bool}>
     */
    public function open(?string $personId): array
    {
        return $personId === null ? [] : array_map(self::facts(...), $this->openJobs($personId));
    }

    /**
     * `job_id` od modelu jako ID otevřené zakázky zákazníka, nebo `null`, když mezi jeho otevřenými
     * není (cizí, uzavřená, neexistující). Zápisové nástroje subjektu tím ověřují zakázku, kterou
     * Bára vybrala; proč ji odmítly, říká každý svým textem za {@see self::NOT_OPEN}.
     */
    public function openId(string $personId, string $jobId): ?string
    {
        $id = strtolower($jobId);
        $open = array_map(fn (Job $job) => $job->id, $this->openJobs($personId));

        return in_array($id, $open, true) ? $id : null;
    }

    /** Zakázka zákazníka i uzavřená ({@see JobLookup::ofPerson()}), nebo `null`. */
    public function ofPerson(string $personId, string $jobId): ?Job
    {
        $job = $this->jobs->ofPerson($personId, $jobId);

        return $job === null || $this->reviews->among([$job->id]) !== [] ? null : $job;
    }

    /** @return array{id: string, title: string, status: string, has_address: bool} */
    public static function facts(Job $job): array
    {
        return ['id' => $job->id, 'title' => $job->title, 'status' => $job->status->value, 'has_address' => $job->site() !== null];
    }

    /** @return list<Job> */
    private function openJobs(string $personId): array
    {
        $jobs = $this->jobs->forPerson($personId);
        $held = $this->reviews->among(array_map(fn (Job $job) => $job->id, $jobs));

        return array_values(array_filter($jobs, fn (Job $job) => ! in_array($job->id, $held, true)));
    }
}
