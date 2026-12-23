<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;

/**
 * Společný první krok nástrojů dokladu z věty řemeslníka (faktura `propose_invoice` #1506, nabídka `draft_quote` #1529):
 * zakázka z `job_id` (zakázka firmy tahu, cizí skryje RLS), jinak jistý zákazník z `name` nebo `person_id`
 * ({@see PersonTargets::certain()}), jinak rada modelu. Vyplněné `job_id`, které zakázku neurčí, je chyba, ne přechod
 * na jméno zákazníka (review #1658 S2). Kterou ze zákazníkových zakázek vzít, rozhoduje každý nástroj sám; nástroje, které
 * berou jedinou otevřenou zakázku a jinak se ptají (nabídka #1529, kontaktní osoba zakázky #1567), sdílí {@see openJob()}.
 * Volá se ve firmě tahu.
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
        if (! self::namesPerson($call)) {
            return ToolOutcome::error($noJob);
        }
        [$person, $candidates] = PersonTargets::certain($call, self::CANDIDATES);

        return $person ?? PersonTargets::unresolved($tool, $candidates, $afterCandidates);
    }

    /**
     * Zákazník, kterého určí {@see of()}: zákazník zakázky z `job_id`, jinak jistý člověk; `null`, když volání neurčí
     * nikoho. Pro {@see TurnTool::person()} nástroje, jehož akce se týká zákazníka i bez zakázky (dokument #2286): brána
     * tak rozhodne pro téhož zákazníka, kterého pak akce ověří. Jen pro nástroje mimo režim zákazníka.
     */
    public static function customerOf(ToolCall $call, AssistantTurn $turn): ?string
    {
        $given = $call->input['job_id'] ?? null;
        if (is_string($given) && trim($given) !== '') {
            return JobPerson::ofJob($call, $turn);
        }

        return self::namesPerson($call)
            ? CompanyContext::run($turn->companyId, fn (): ?string => PersonTargets::certain($call, self::CANDIDATES)[0]?->id)
            : null;
    }

    /** Nese volání jméno nebo `person_id`? */
    private static function namesPerson(ToolCall $call): bool
    {
        return array_filter([$call->input['name'] ?? null, $call->input['person_id'] ?? null], fn (mixed $given) => is_string($given) && trim($given) !== '') !== [];
    }

    /**
     * Jediná otevřená zakázka člověka ({@see JobLookup::forPerson()}), jinak rada modelu: bez otevřené zakázky `$noOpen`
     * (`%s` je jméno člověka), s víc otevřenými výpis nejvýš {@see OFFERED_OPEN} zakázek se skutečným počtem a za ním
     * `$which`, ze kterého se Bára zeptá, kterou řemeslník myslí. Nic se přitom nezapíše.
     *
     * @param  string  $tool  jméno nástroje pro výpis zakázek
     */
    public static function openJob(Person $person, string $tool, string $noOpen, string $which): Job|ToolOutcome
    {
        $open = app(JobLookup::class)->forPerson($person->id);
        if (count($open) === 1) {
            return $open[0];
        }
        if ($open === []) {
            return ToolOutcome::error(sprintf($noOpen, $person->shownName() ?? 'Zákazník'));
        }
        $listed = SourcedResult::of($tool, [
            'open_jobs' => array_map(CustomerJobs::facts(...), array_slice($open, 0, self::OFFERED_OPEN)),
            'all_open_jobs' => count($open),
        ]);

        return $listed->saying($listed->text."\n\n".$which);
    }
}
