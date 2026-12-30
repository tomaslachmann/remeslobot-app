<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Context\OpenJobs\OpenJobBriefs;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\Jobs\JobStatusPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Zakázky zákazníka tahu pro model (#345 G5, část 4c): jediný tvar zakázky (`id`, `title`,
 * `status`, `has_address`) pro čtecí nástroje subjektu `list_jobs` a `get_job_details`, aby
 * model viděl zakázku v obou stejně a `id` mohl poslat dalšímu nástroji. Stejný tvar nese od #1197 i kontext
 * tahu (vrstva 5) se zápisem poptávky ({@see OpenJobBriefs}). Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 *
 * `has_address` říká jen, jestli zakázka má místo realizace (#866), aby se Bára na adresu neptala
 * podruhé; adresu samu tvar nenese.
 *
 * Zakázka, která čeká na kontrolu řemeslníka ({@see JobsUnderReview}, #738), tu do jeho rozhodnutí
 * není: Bára na ni u zákazníka nenaváže, jako by neexistovala. Řemeslník ji vidí ({@see self::forTradesman()}).
 */
final readonly class CustomerJobs
{
    /** Začátek odmítnutí zakázky, která mezi otevřenými zakázkami zákazníka není ({@see self::openId()}). */
    public const string NOT_OPEN = 'Zakázka není mezi otevřenými zakázkami zákazníka z místnosti.';

    public function __construct(private JobLookup $jobs, private JobsUnderReview $reviews, private JobStatusPolicy $policy, private bool $hidesUnderReview = true) {}

    /** Tytéž zakázky pro rozhovor s řemeslníkem: i ty, které čekají na jeho kontrolu. */
    public function forTradesman(): self
    {
        return new self($this->jobs, $this->reviews, $this->policy, false);
    }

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
     * Otevřené zakázky jako {@see self::open()} i s adresou místa realizace (`job_site_address`, doslovný text, i neověřená).
     * Jen pro rozhovor s řemeslníkem (`get_person_contact`, #1995); zákazník adresu v kontextu nedostane, jen `has_address`.
     *
     * @return list<array{id: string, title: string, status: string, has_address: bool, job_site_address: string|null}>
     */
    public function openWithAddress(string $personId): array
    {
        return array_map(fn (Job $job): array => [...self::facts($job), 'job_site_address' => $job->site()?->address], $this->openJobs($personId));
    }

    /**
     * Otevřené zakázky člověka, kvůli kterým jeho nová práce nevzniká (#1188): žádné, když `$separate` (model řekl, že
     * jde o jinou práci, nebo volání práci pod svým klíčem už založilo), jinak všechny otevřené. Jestli jde o jinou
     * práci, pozná model; kód chce jen, aby to řekl strukturovaně (ADR 0041). Jedno pravidlo pro novou poptávku
     * zákazníka i zakázku z věty řemeslníka (#1573).
     *
     * @return list<array{id: string, title: string, status: string, has_address: bool}>
     */
    public function blockingNewWork(string $personId, bool $separate): array
    {
        return $separate ? [] : $this->open($personId);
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

    /**
     * Dotaz na všechny zakázky zákazníka, i uzavřené, pro výpis po stránkách. Založené omylem v něm nejsou, stejně jako
     * v Šuplíku ({@see Job::withoutCreatedByMistake()}).
     *
     * @return Builder<Job>
     */
    public function ofCustomer(string $personId): Builder
    {
        return Job::withoutCreatedByMistake(Job::query()->where('customer_person_id', $personId)
            ->whereNotIn('id', $this->hidesUnderReview ? $this->reviews->ofPerson($personId) : []));
    }

    /**
     * Kolik má zákazník uzavřených zakázek: tytéž, které vypíše `list_jobs` se status closed. V kontextu tahu Báře říká,
     * že je kde hledat (#137); které to jsou, zjistí až nástrojem. V místnosti bez člověka (`null`) žádné.
     */
    public function closedCount(?string $personId): int
    {
        return $personId === null ? 0 : $this->ofCustomer($personId)->whereNotIn('status', array_column($this->policy->openStatuses(), 'value'))->count();
    }

    /** Zakázka zákazníka i uzavřená ({@see JobLookup::ofPerson()}), nebo `null`. */
    public function ofPerson(string $personId, string $jobId): ?Job
    {
        $job = $this->jobs->ofPerson($personId, $jobId);

        return $job === null || $this->underReview([$job])->contains($job->id) ? null : $job;
    }

    /**
     * Kam se k zákazníkovi může jet: ověřená místa realizace jeho otevřených zakázek. `null` = místo se neví: zakázka ho
     * nemá, nebo jich zákazník nemá právě jednu, takže není jasné, ke které se na termín ptá (jako `list_free_slots`).
     *
     * @return non-empty-list<string|null>
     */
    public function placeIds(string $personId): array
    {
        $places = array_map(fn (Job $job): ?string => $job->site()?->placeId, $this->openJobs($personId));

        return count($places) === 1 ? $places : [null, ...$places];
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
        $held = $this->underReview($jobs);

        return array_values(array_filter($jobs, fn (Job $job) => ! $held->contains($job->id)));
    }

    /**
     * @param  list<Job>  $jobs
     * @return Collection<int, string>
     */
    private function underReview(array $jobs): Collection
    {
        return collect($this->hidesUnderReview ? $this->reviews->among(array_map(fn (Job $job) => $job->id, $jobs)) : []);
    }
}
