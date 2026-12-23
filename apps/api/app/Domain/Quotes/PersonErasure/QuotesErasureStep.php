<?php

namespace App\Domain\Quotes\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Jobs\CustomerChange\SentQuoteBlocker;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\JobStatus\DeclineQuotesOfLostJob;
use App\Domain\Quotes\Pdf\QuoteRenders;
use App\Domain\Quotes\Quote;

/**
 * Krok výmazu člověka pro nabídky jeho zakázek (#296): odeslaná nabídka, která čeká na odpověď, se odmítne a zařazený
 * odkaz na ni stáhne, stejně jako u ztracené zakázky ({@see DeclineQuotesOfLostJob}). Platí i pro zakázku, kterou výmaz
 * zruší, a pro dokončenou: přijetí v portálu by zrušenou zakázku vymazaného znovu otevřelo (#2050). Koncept, přijatá ani
 * jinak uzavřená nabídka se nemění, jen PDF odeslaných verzí zmizí; PDF přijaté verze zůstane ({@see QuoteRenders}).
 * Zakázku s odeslanou nabídkou na jiného zákazníka přepsat nejde ({@see SentQuoteBlocker}), PDF tedy stačí hledat
 * u současných zakázek. Důvod, proč zákazník nabídku odmítl, zmizí ze vstupu příkazu (#1570), i u zakázky, která od něj
 * mezitím přešla na jiného zákazníka ({@see JobTenures}).
 *
 * Zakázka se zamyká před nabídkou, jako u odeslání a přijetí nabídky.
 */
final readonly class QuotesErasureStep implements ErasureStep
{
    public function __construct(private JobTenures $tenures) {}

    public function name(): string
    {
        return 'quotes';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobs = Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->lock('for no key update')->get();
        foreach ($jobs as $job) {
            DeclineQuotesOfLostJob::declineSent($context, $job->id);
        }
        QuoteRenders::erase(array_values($jobs->map(fn (Job $job): string => $job->id)->all()));
        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            /** @var list<string> $quoteIds */
            $quoteIds = Quote::query()->whereIn('job_id', $tenure->jobIds)->orderBy('id')->pluck('id')->all();
            InvocationInput::redact($context, DeclineQuote::class, ['quoteId' => $quoteIds], during: $tenure->period);
        }
    }
}
