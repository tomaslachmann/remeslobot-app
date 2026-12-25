<?php

namespace App\Domain\Quotes\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\InvocationInput;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\CustomerChange\SentQuoteBlocker;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\JobStatus\DeclineQuotesOfLostJob;
use App\Domain\Quotes\Pdf\QuoteRenders;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteBasis;
use App\Domain\Quotes\QuoteRevision;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro nabídky jeho zakázek (#296, #1569; zakladatel 23. 12. 2026: „Smazat, přijatou nabídku nechat“,
 * „Doplnit výmaz, text nechat“): nepřijatá nabídka zmizí celá, se všemi verzemi, položkami i důvodem odmítnutí, ať je to
 * koncept, čekající, odmítnutá, nebo stažená. Zůstane nabídka, která je podkladem ({@see QuoteBasis}): přijatá, a u zakázky
 * s vystaveným dokladem každá, která odešla. Zmizí z ní důvod odmítnutí (slova zákazníka), rozepsaná úprava, kterou
 * zákazník nikdy neviděl, a PDF ostatních verzí ({@see QuoteRenders}).
 *
 * Čekající nabídka se napřed odmítne a zařazený odkaz na ni stáhne, stejně jako u ztracené zakázky
 * ({@see DeclineQuotesOfLostJob}). Platí i pro zakázku, kterou výmaz zruší, a pro dokončenou.
 *
 * Zakázku s nabídkou, která už odešla, na jiného zákazníka přepsat nejde ({@see SentQuoteBlocker}), taková nabídka tedy
 * patří současnému zákazníkovi. Koncept se zakázkou přejít může: patří tomu, komu zakázka patřila, když se psaly jeho
 * položky ({@see JobTenures::strictlyOfPersons()}, stejně jako soubory). Koncept, který řemeslník po přepsání upravil nebo
 * odeslal novému zákazníkovi, zůstane.
 *
 * Důvod odmítnutí zmizí i ze vstupu příkazu (#1570), i u zakázky, která od něj mezitím přešla na jiného zákazníka.
 *
 * Zmizí i důvod, který k nabídce jiného zákazníka napsal vymazaný jako kontaktní osoba ({@see self::eraseReasonsBy()});
 * nabídka zůstane.
 *
 * Zakázka se zamyká před nabídkou, jako u odeslání a přijetí nabídky.
 */
final readonly class QuotesErasureStep implements ErasureStep
{
    public function __construct(private JobTenures $tenures, private EventLog $events) {}

    public function name(): string
    {
        return 'quotes';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobIds = JobCustomer::lockJobsOf($personIds);
        foreach ($jobIds as $jobId) {
            DeclineQuotesOfLostJob::declineSent($context, $jobId);
        }
        // Vstupy se hledají podle ID nabídek, proto dřív, než nabídky zmizí.
        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            /** @var list<string> $quoteIds */
            $quoteIds = Quote::query()->whereIn('job_id', $tenure->jobIds)->orderBy('id')->pluck('id')->all();
            InvocationInput::redact($context, DeclineQuote::class, ['quoteId' => $quoteIds], during: $tenure->period);
        }
        $this->eraseQuotes($jobIds, $personIds);
        $this->eraseReasonsBy($context, $personIds);
    }

    /**
     * Důvod, kterým nabídku na zakázku jiného zákazníka odmítl vymazaný jako kontaktní osoba. Kdo odmítl, říká aktér
     * události; sloupec drží důvod posledního odmítnutí, takže rozhoduje poslední.
     *
     * @param  non-empty-list<string>  $personIds
     */
    private function eraseReasonsBy(ActionContext $context, array $personIds): void
    {
        /** @var list<string> $declined */
        $declined = Quote::query()->whereNotNull('decline_reason')->orderBy('id')->pluck('id')->all();
        $theirs = array_keys(array_filter($this->events->latestOf(QuoteDeclined::class, $declined),
            fn (StoredEvent $event): bool => $event->actorKind === ActorKind::CustomerLink->value && in_array($event->actorId, $personIds, true)));
        foreach (Quote::query()->whereKey($theirs)->orderBy('id')->lock('for no key update')->get() as $quote) {
            $quote->decline_reason = null;
            $quote->save();
        }
        InvocationInput::redact($context, DeclineQuote::class, ['quoteId' => $theirs]);
    }

    /**
     * @param  list<string>  $jobIds  současné zakázky člověka
     * @param  non-empty-list<string>  $personIds
     */
    private function eraseQuotes(array $jobIds, array $personIds): void
    {
        $tenures = $this->tenures->strictlyOfPersons($personIds);
        $quotes = Quote::query()
            ->whereIn('job_id', array_unique([...$jobIds, ...array_merge(...array_map(fn (JobTenure $tenure): array => $tenure->jobIds, $tenures))]))
            ->orderBy('id')->lock('for no key update')->get();
        // Podklad se čte jednou pro nabídky i jejich PDF: doklad vystavený mezi dvěma čteními by nechal nabídku bez PDF.
        $basis = QuoteBasis::revisionsOf($quotes);
        QuoteRenders::erase($quotes->whereInStrict('job_id', $jobIds), $basis);
        foreach ($quotes as $quote) {
            // Položky se čtou až pod zámkem nabídky: souběžná úprava konceptu je zapisuje znovu.
            $theirs = $quote->state === Quote::DRAFT ? self::writtenDuring($tenures, $quote) : in_array($quote->job_id, $jobIds, true);
            if (! $theirs) {
                continue;
            }
            if (isset($basis[$quote->id])) {
                $quote->decline_reason = null;
                $quote->save();
                $quote->deleteUnsentRevision();
            } else {
                $quote->deleteWithRevisions();
            }
        }
    }

    /**
     * Psaly se položky konceptu, dokud zakázka patřila vymazávanému? Každá úprava konceptu je zapisuje všechny znovu
     * ({@see QuoteRevision::write()}).
     *
     * @param  list<JobTenure>  $tenures
     */
    private static function writtenDuring(array $tenures, Quote $quote): bool
    {
        $revisions = QuoteRevision::query()->where('quote_id', $quote->id)->select('id');

        return array_any($tenures, fn (JobTenure $tenure): bool => in_array($quote->job_id, $tenure->jobIds, true)
            && DB::table('quote_lines')->whereIn('revision_id', $revisions)->whereRaw(...$tenure->period->condition())->exists());
    }
}
