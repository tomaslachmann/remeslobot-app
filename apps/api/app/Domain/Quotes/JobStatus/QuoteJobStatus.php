<?php

namespace App\Domain\Quotes\JobStatus;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;

/**
 * Stav zakázky podle nabídky (#1534, ADR 0002): odeslání nabídky ({@see SendQuote}) posune zakázku na „nabídnuto“,
 * přijetí ({@see AcceptQuote}) na „domluveno“. Přechod je automatický ({@see AdvanceJobStatus}), takže jde jen dopředu
 * podle {@see JobStatusPolicy::allows()}: zakázka, která už je dál nebo je uzavřená, se nemění a nabídka kvůli tomu
 * neselže. Druhá nabídka téže zakázky (vícepráce) stav tedy neposune, domluveno nastane přijetím první z nich.
 * Odmítnutí ani stažení nabídky stav zakázky nemění: ztracenou zakázku dělá řemeslník (story Poptávka a zakázka).
 */
final class QuoteJobStatus
{
    /**
     * Zamkne zakázku nabídky dřív než nabídku: pořadí zámků zakázka, pak nabídka, stejně jako ztracená zakázka,
     * která odmítá čekající nabídky ({@see DeclineQuotesOfLostJob}). Opačné pořadí by se s ní mohlo zablokovat.
     */
    public static function lockJob(string $quoteId): Job
    {
        return LockedAggregate::find(Job::class, AggregateLookup::find(Quote::class, $quoteId)->job_id);
    }

    /**
     * Posune zamčenou zakázku `$job` na `$status`, když to automatický přechod dovolí; jinak ji nechá být.
     *
     * TODO(#2050): odeslání i přijetí nabídky u ztracené nebo zrušené zakázky ji otevře (rozhodnutí zakladatele 13. 12.);
     * dnes zakázka zůstane uzavřená a stráž podnětů přijetí u ní zahodí.
     *
     * @throws Rejection
     */
    public static function advance(ActionContext $context, Job $job, JobStatus $status): void
    {
        if (app(JobStatusPolicy::class)->allows($job->status, $status)) {
            (new AdvanceJobStatus($job->id, $status))->handle($context);
        }
    }
}
