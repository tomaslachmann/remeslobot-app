<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;

/**
 * Společný první krok nástrojů dokladu z věty řemeslníka (faktura `propose_invoice` #1506, nabídka `draft_quote` #1529):
 * zakázka z `job_id` (zakázka firmy tahu, cizí skryje RLS), jinak jistý zákazník z `name` nebo `person_id`
 * ({@see PersonTargets::certain()}), jinak rada modelu. Vyplněné `job_id`, které zakázku neurčí, je chyba, ne přechod
 * na jméno zákazníka (review #1658 S2). Kterou ze zákazníkových zakázek vzít, rozhoduje každý nástroj sám. Volá se
 * ve firmě tahu.
 */
final class JobOrCustomer
{
    /** Kolik otevřených zakázek nese výpis, ze kterého se Bára zeptá, kterou zakázku řemeslník myslí. */
    public const int OFFERED_OPEN = 10;

    private const int CANDIDATES = 5;

    /**
     * @param  string  $tool  jméno nástroje pro výpis kandidátů
     * @param  string  $noJob  chyba, když volání zakázku ani zákazníka neurčí
     * @param  string  $afterCandidates  co dál, když jménu odpovídá víc lidí
     */
    public static function of(ToolCall $call, AssistantTurn $turn, string $tool, string $noJob, string $afterCandidates): Job|Person|ToolOutcome
    {
        $given = $call->input['job_id'] ?? null;
        if (is_string($given) && trim($given) !== '') {
            $jobId = JobPerson::knownJobId($call, $turn);

            return $jobId === null ? ToolOutcome::error($noJob) : Job::query()->findOrFail($jobId);
        }
        $named = array_filter([$call->input['name'] ?? null, $call->input['person_id'] ?? null], fn (mixed $given) => is_string($given) && trim($given) !== '');
        if ($named === []) {
            return ToolOutcome::error($noJob);
        }
        [$person, $candidates] = PersonTargets::certain($call, self::CANDIDATES);

        return $person ?? PersonTargets::unresolved($tool, $candidates, $afterCandidates);
    }
}
