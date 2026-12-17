<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Jobs;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\Events\JobStatusChanged;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Dokončená zakázka ve složce zakázky (#1576, story #55, UC-6): kdy se dokončila, jakou nabídku zákazník přijal (verze
 * z {@see SentQuotes} a částka ze snímku verze k vyslovení s větou o dani, {@see QuoteRevision::spokenPayable()}) a jaké doklady k ní byly vystavené
 * ({@see DocumentBilling::issuedFactsOfJob()}). Zakázka bez dokladu to říká polem `without_document`, které se
 * dívá jen na doklady zakázky; doklady zákazníka bez zakázky ({@see DocumentBilling::issuedFactsForPerson()}) jsou zvlášť
 * v `customer_documents_without_job`. Jen fakta, žádné pravidlo
 * „po 24 hodinách“: jestli a kdy se řemeslníka na doklad zeptat, posoudí Bára sama (ADR 0044). Otevřená zakázka nemá nic.
 * Jen složka zakázky: složka člověka čte jeho otevřené zakázky, dokončená v ní není.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class FinishedJobItems implements OpenItemSource
{
    public const string NAME = 'finished_job';

    public function __construct(private EventLog $events) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $jobId = $focus['job_id'];
        $job = $jobId === null ? null : Job::query()->find($jobId);
        if ($job === null || $job->status !== JobStatus::Completed) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $today = $timezone->localDate($now);
        $documents = DocumentBilling::issuedFactsOfJob($job->id, $today);
        // Doklad na zákazníka bez zakázky (ADR 0002) může být právě ten k téhle zakázce; `without_document` ho nepočítá.
        $customerDocuments = DocumentBilling::issuedFactsForPerson($job->customer_person_id, $today);
        $finished = $this->events->latest(JobStatusChanged::class, $job->id);
        $quotes = $this->acceptedQuotes($job->id, $limit);

        return [[
            'job_id' => $job->id,
            ...($finished === null ? [] : ['completed_at' => IsoTimeRange::instantIn($finished->occurredAt, $timezone)]),
            ...($quotes === [] ? [] : ['accepted_quotes' => $quotes]),
            'without_document' => $documents === [],
            ...($documents === [] ? [] : ['documents' => array_slice($documents, 0, $limit)]),
            ...($customerDocuments === [] ? [] : ['customer_documents_without_job' => array_slice($customerDocuments, 0, $limit)]),
        ]];
    }

    /**
     * Přijaté nabídky zakázky: ID, číslo poslední odeslané verze a částka k úhradě z jejího snímku ve tvaru
     * k vyslovení s větou o dani ({@see QuoteRevision::spokenPayable()}, #2059).
     *
     * @return list<array<string, mixed>>
     */
    private function acceptedQuotes(string $jobId, int $limit): array
    {
        $ids = Quote::query()->where('job_id', $jobId)->where('state', Quote::ACCEPTED)
            ->orderBy('created_at')->orderBy('id')->limit($limit)->pluck('id')->all();
        $ids = array_values(array_filter($ids, is_string(...)));
        $revisions = SentQuotes::latestOf($ids);

        $quotes = [];
        foreach ($ids as $id) {
            $revision = $revisions[$id] ?? null;
            $payable = $revision?->spokenPayable();
            $quotes[] = [
                'quote_id' => $id,
                ...($revision === null ? [] : ['revision_no' => $revision->revision_no]),
                ...($payable === null ? [] : ['payable' => $payable]),
            ];
        }

        return $quotes;
    }
}
