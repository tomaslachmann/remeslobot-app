<?php

namespace App\Domain\Assistant\Tools\DraftQuote;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;

/**
 * Zakázka nové nabídky z volání `draft_quote` (#1529). Zakázku určí `job_id` (zakázka firmy tahu, cizí skryje RLS),
 * jinak zákazník (`name`, `person_id`, {@see PersonTargets::certain()}) a jeho jediná otevřená zakázka
 * ({@see JobLookup::forPerson()}): má-li jich víc, nic se nezaloží a Bára dostane výpis, ze kterého se zeptá; bez
 * otevřené zakázky řekne, že ji je potřeba nejdřív založit. Zakázku nástroj nezakládá (patří do story Poptávka
 * a zakázka). Ověření zakázky a člověka sdílí s fakturou z věty (`InvoiceJob`); výběr se liší jen tím, že nabídka
 * jde na otevřenou zakázku (#1529), kdežto faktura na kteroukoli. Volá se ve firmě tahu.
 */
final class QuoteJob
{
    public const string NOT_DRAFTED = 'Nabídka nevznikla: ';

    private const int CANDIDATES = 5;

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
        // Vyplněné `job_id`, které zakázku neurčí, je chyba, ne přechod na jméno zákazníka (jako u faktury).
        $given = $call->input['job_id'] ?? null;
        if (is_string($given) && trim($given) !== '') {
            $jobId = JobPerson::knownJobId($call, $turn);

            return $jobId === null ? ToolOutcome::error(self::NO_JOB) : Job::query()->findOrFail($jobId);
        }
        $named = array_filter([$call->input['name'] ?? null, $call->input['person_id'] ?? null], fn (mixed $given) => is_string($given) && trim($given) !== '');
        if ($named === []) {
            return ToolOutcome::error(self::NO_JOB);
        }
        [$person, $candidates] = PersonTargets::certain($call, self::CANDIDATES);
        if ($person === null) {
            return PersonTargets::unresolved(DraftQuoteTool::NAME, $candidates, self::AFTER_CANDIDATES);
        }
        $open = app(JobLookup::class)->forPerson($person->id);

        return match (count($open)) {
            0 => ToolOutcome::error(sprintf(self::NO_OPEN_JOB, $person->shownName() ?? 'Zákazník')),
            1 => $open[0],
            default => self::which($open),
        };
    }

    /** @param list<Job> $open */
    private static function which(array $open): ToolOutcome
    {
        $listed = SourcedResult::of(DraftQuoteTool::NAME, ['open_jobs' => array_map(CustomerJobs::facts(...), $open)]);

        return $listed->saying($listed->text."\n\n".self::WHICH);
    }
}
