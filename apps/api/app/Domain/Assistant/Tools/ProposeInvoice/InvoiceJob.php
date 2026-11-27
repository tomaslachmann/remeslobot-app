<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;

/**
 * Zakázka, kterou faktura z volání `propose_invoice` (#1506) fakturuje, a její čekající koncept. Stav zakázky
 * nerozhoduje: faktura jde i na hotovou, starou, zrušenou nebo už fakturovanou zakázku (zakladatel 27. 11. 2026,
 * UC-11 až UC-14 story #51). Zakázku určí `job_id` (zakázka firmy tahu, cizí skryje RLS), jinak zákazník (`name`,
 * `person_id`, {@see PersonTargets::certain()}): jeho jediná zakázka se vezme bez ptání; má-li jich víc, nic se
 * nezaloží a Bára dostane nabídku otevřených a naposledy dokončených, ze které se zeptá (UC-15). Zákazník bez zakázky
 * fakturu zatím nedostane (TODO(#1659): faktura na kontakt bez zakázky); zakázku nástroj nezakládá. Volá se ve firmě tahu.
 */
final class InvoiceJob
{
    public const string NOT_PROPOSED = 'Faktura nevznikla: ';

    private const int CANDIDATES = 5;

    /** Kolik otevřených a kolik naposledy dokončených zakázek nabídka nese, ať to není celý archiv. */
    private const int OFFERED_OPEN = 10;

    private const int OFFERED_COMPLETED = 3;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_PROPOSED.'zakázku ve firmě nenajdu. Pošli job_id zakázky, nebo jméno zákazníka v name.';

    /** TODO(#746): změna textu pro model bez evalu. TODO(#1659): faktura na kontakt bez zakázky. */
    public const string NO_JOB_FOR_CUSTOMER = self::NOT_PROPOSED.'%s nemá žádnou zakázku a fakturu bez zakázky zatím neumím vystavit. Řekni to řemeslníkovi na rovinu; zakázku kvůli faktuře nezakládej.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = 'Nic se nezaložilo: zákazník má víc zakázek. Zeptej se řemeslníka, kterou fakturuje, a nabídni mu zakázky z výpisu. '
        .'Když jmenuje starší zakázku, která ve výpisu není, najdi ji přes search_records. Pak pošli propose_invoice znovu s jejím job_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string AFTER_CANDIDATES = 'Nic se nezaložilo. Pošli propose_invoice znovu s person_id zákazníka, kterého řemeslník myslí; když to z jeho slov není jasné, zeptej se ho.';

    /** Zakázka z volání, nebo rada modelu. */
    public static function of(ToolCall $call, AssistantTurn $turn): Job|ToolOutcome
    {
        // Vyplněné `job_id`, které zakázku neurčí, je chyba, ne přechod na jméno zákazníka (review #1658 S2).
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
            return PersonTargets::unresolved(ProposeInvoiceTool::NAME, $candidates, self::AFTER_CANDIDATES);
        }
        $jobs = Job::query()->where('customer_person_id', $person->id)->orderBy('created_at')->orderBy('id')->get();

        return match ($jobs->count()) {
            0 => ToolOutcome::error(sprintf(self::NO_JOB_FOR_CUSTOMER, $person->shownName() ?? 'Zákazník')),
            1 => $jobs->firstOrFail(),
            default => self::offer(array_values($jobs->all())),
        };
    }

    /**
     * Čekající koncept faktury zakázky, který faktura použije, nebo `null`. Koncept po odmítnuté kartě zůstává a další
     * faktura z věty ho použije; je-li jich víc, nejstarší.
     */
    public static function draft(Job $job): ?Document
    {
        return Document::query()->where('job_id', $job->id)->where('doc_type', InvoiceType::NAME)->where('state', Document::DRAFT)
            ->orderBy('created_at')->orderBy('id')->first();
    }

    /**
     * Nabídka pro otázku, kterou zakázku: otevřené od nejstarší a naposledy dokončené, obojí se stropem, a kolik
     * zakázek zákazník má celkem. Bez otevřených i dokončených (jen zrušené nebo ztracené) poslední zakázky.
     *
     * @param  list<Job>  $jobs  všechny zakázky zákazníka od nejstarší
     */
    private static function offer(array $jobs): ToolOutcome
    {
        $policy = app(JobStatusPolicy::class);
        $open = array_slice(array_values(array_filter($jobs, fn (Job $job) => ! $policy->isTerminal($job->status))), 0, self::OFFERED_OPEN);
        $completed = array_slice(array_reverse(array_values(array_filter($jobs, fn (Job $job) => $job->status === JobStatus::Completed))), 0, self::OFFERED_COMPLETED);
        $offer = ['open_jobs' => array_map(CustomerJobs::facts(...), $open), 'recently_completed_jobs' => array_map(CustomerJobs::facts(...), $completed)];
        // Jen zrušené nebo ztracené zakázky: nabídka nesmí být prázdná, nabídnou se poslední bez ohledu na stav (review #1658 L5).
        if ($open === [] && $completed === []) {
            $offer = ['recent_jobs' => array_map(CustomerJobs::facts(...), array_slice(array_reverse($jobs), 0, self::OFFERED_COMPLETED))];
        }
        $listed = SourcedResult::of(ProposeInvoiceTool::NAME, [...$offer, 'all_jobs' => count($jobs)]);

        return $listed->saying($listed->text."\n\n".self::WHICH);
    }
}
