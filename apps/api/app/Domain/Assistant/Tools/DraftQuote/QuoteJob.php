<?php

namespace App\Domain\Assistant\Tools\DraftQuote;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\JobOrCustomer;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\People\Person;
use App\Domain\Quotes\Quote;
use Illuminate\Database\Query\Builder;

/**
 * Zakázka nové nabídky z volání `draft_quote` (#1529). Zakázku určí `job_id` (zakázka firmy tahu, cizí skryje RLS),
 * jinak zákazník (`name`, `person_id`, {@see PersonTargets::certain()}) a jeho jediná otevřená zakázka
 * ({@see JobLookup::forPerson()}): má-li jich víc, nic se nezaloží a Bára dostane výpis, ze kterého se zeptá; bez
 * otevřené zakázky řekne, že ji je potřeba nejdřív založit. Zakázku nástroj nezakládá (patří do story Poptávka
 * a zakázka). Ověření zakázky a člověka sdílí s fakturou z věty ({@see JobOrCustomer}); výběr se liší jen tím, že
 * nabídka jde na otevřenou zakázku (#1529), kdežto faktura na kteroukoli. Volá se ve firmě tahu.
 */
final class QuoteJob
{
    public const string NOT_DRAFTED = 'Nabídka nevznikla: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_DRAFTED.'zakázku ve firmě nenajdu. Pošli job_id zakázky, nebo jméno zákazníka v name.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_OPEN_JOB = self::NOT_DRAFTED.'%s nemá žádnou otevřenou zakázku a nabídka patří k zakázce. '
        .'Řekni řemeslníkovi na rovinu, že zakázku je potřeba nejdřív založit; nabídku bez zakázky nezakládej.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = 'Nic se nezaložilo: zákazník má víc otevřených zakázek. Zeptej se řemeslníka, ke které nabídka patří, a nabídni mu zakázky z výpisu. '
        .'Pak pošli draft_quote znovu s jejím job_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string AFTER_CANDIDATES = 'Nic se nezaložilo. Pošli draft_quote znovu s person_id zákazníka, kterého řemeslník myslí; když to z jeho slov není jasné, zeptej se ho.';

    /** Zakázka z volání, nebo rada modelu. */
    public static function of(ToolCall $call, AssistantTurn $turn): Job|ToolOutcome
    {
        $person = JobOrCustomer::of($call, $turn, DraftQuoteTool::NAME, self::NO_JOB, self::AFTER_CANDIDATES);
        if (! $person instanceof Person) {
            return $person;
        }
        $open = app(JobLookup::class)->forPerson($person->id);

        return match (count($open)) {
            0 => ToolOutcome::error(sprintf(self::NO_OPEN_JOB, $person->shownName() ?? 'Zákazník')),
            1 => $open[0],
            default => self::which($open),
        };
    }

    /**
     * Rozpracovaný koncept nabídky zakázky, do kterého nástroj bez `quote_id` zapíše místo nové nabídky (jako čekající
     * koncept faktury, `InvoiceJob::draft()`), nebo `null`. Koncept je nabídka s neodeslanou verzí, která ještě není
     * přijatá; je-li jich víc, nejstarší.
     */
    public static function draft(Job $job): ?Quote
    {
        return Quote::query()->where('job_id', $job->id)->where('state', '!=', Quote::ACCEPTED)
            ->whereExists(fn (Builder $revisions) => $revisions->from('quote_revisions')->whereColumn('quote_revisions.quote_id', 'quotes.id')->whereNull('sent_at'))
            ->orderBy('created_at')->orderBy('id')->first();
    }

    /**
     * Výpis otevřených zakázek pro otázku, kterou zakázku, se stejným stropem jako u faktury.
     *
     * @param  list<Job>  $open
     */
    private static function which(array $open): ToolOutcome
    {
        $listed = SourcedResult::of(DraftQuoteTool::NAME, [
            'open_jobs' => array_map(CustomerJobs::facts(...), array_slice($open, 0, JobOrCustomer::OFFERED_OPEN)),
            'all_open_jobs' => count($open),
        ]);

        return $listed->saying($listed->text."\n\n".self::WHICH);
    }
}
