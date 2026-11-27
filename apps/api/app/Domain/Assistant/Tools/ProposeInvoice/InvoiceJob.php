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

/**
 * Zakázka, kterou faktura z volání `propose_invoice` (#1506) fakturuje, a její čekající koncept. Zakázku určí `job_id`
 * (jakákoli zakázka firmy tahu, cizí skryje RLS), jinak zákazník (`name`, `person_id`, {@see PersonTargets::certain()})
 * a jeho jediná otevřená zakázka ({@see CustomerJobs}). Co nejde, vrátí jako radu modelu a nic se nezaloží: zákazník
 * neurčený jistě, bez otevřené zakázky, nebo s víc otevřenými (Bára se zeptá, kterou). Zakázku nástroj nezakládá
 * (story Poptávka a zakázka). Volá se ve firmě tahu.
 */
final class InvoiceJob
{
    public const string NOT_PROPOSED = 'Faktura nevznikla: ';

    private const int CANDIDATES = 5;

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_PROPOSED.'zakázku ve firmě nenajdu. Pošli job_id zakázky, nebo jméno zákazníka v name.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_OPEN_JOB = self::NOT_PROPOSED.'%s nemá otevřenou zakázku a zakázku tenhle nástroj nezakládá. Řekni to řemeslníkovi; když myslí už hotovou zakázku, najdi ji přes search_records a pošli její job_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = 'Nic se nezaložilo: zákazník má víc otevřených zakázek. Zeptej se řemeslníka, kterou fakturuje, a pak pošli propose_invoice znovu s jejím job_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string AFTER_CANDIDATES = 'Nic se nezaložilo. Pošli propose_invoice znovu s person_id zákazníka, kterého řemeslník myslí; když to z jeho slov není jasné, zeptej se ho.';

    /** Zakázka z volání, nebo rada modelu. */
    public static function of(ToolCall $call, AssistantTurn $turn): Job|ToolOutcome
    {
        if (JobPerson::jobId($call) !== null) {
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
        $open = app(CustomerJobs::class)->forTradesman()->open($person->id);
        if (count($open) === 1) {
            return Job::query()->findOrFail($open[0]['id']);
        }
        $listed = SourcedResult::of(ProposeInvoiceTool::NAME, ['open_jobs' => $open]);

        return $open === [] ? ToolOutcome::error(sprintf(self::NO_OPEN_JOB, $person->shownName() ?? 'Zákazník')) : $listed->saying($listed->text."\n\n".self::WHICH);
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
}
