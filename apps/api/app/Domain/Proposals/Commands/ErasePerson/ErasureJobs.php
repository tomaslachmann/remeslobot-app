<?php

namespace App\Domain\Proposals\Commands\ErasePerson;

use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\Jobs\JobStatus;

/**
 * Zakázky člověka, o kterých karta výmazu říká předem, co se s nimi stane (#1568, zakladatel 22. 12. 2026: „Říct předem
 * a uzavřít (Doporučeno)“): otevřené výmaz uzavře a domluvené bez vystavené faktury už potom vyfakturovat nejde
 * (doklad by neměl odběratele). Čte ve firmě z `CompanyContext::run()`, od nejstarší.
 */
final readonly class ErasureJobs
{
    /** Domluvená práce: za tu se fakturuje; poptávka a nabídka ještě ne, ztracená a zrušená už ne. */
    private const array AGREED = [JobStatus::Agreed, JobStatus::InProgress, JobStatus::Completed];

    public function __construct(private JobLookup $jobs) {}

    /** @return list<string> ID otevřených zakázek */
    public function open(string $personId): array
    {
        return array_map(fn (Job $job): string => $job->id, $this->jobs->forPerson($personId));
    }

    /** @return list<string> ID domluvených i dokončených zakázek bez vystavené faktury */
    public function unbilled(string $personId): array
    {
        /** @var list<string> $agreed */
        $agreed = Job::query()->where('customer_person_id', $personId)->whereIn('status', self::AGREED)
            ->orderBy('created_at')->orderBy('id')->pluck('id')->all();
        $states = DocumentBilling::ofJobs($agreed, Company::current()->today());

        return array_values(array_filter($agreed, fn (string $id): bool => $states[$id] === BillingState::None));
    }
}
