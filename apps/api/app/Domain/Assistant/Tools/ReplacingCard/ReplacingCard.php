<?php

namespace App\Domain\Assistant\Tools\ReplacingCard;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;

/**
 * Jedna čekající karta na jednu věc (review #1920 S2): karta z pokynu řemeslníka vzniká pod klíčem skupiny té věci
 * (`reschedule_appointment:{appointment_id}`) a čekající kartu pod týmž klíčem nahradí. Řemeslník, který před schválením
 * řekne jiný čas („ne, radši pátek“), tak nemá dvě karty, z nichž by šly schválit obě. Nahrazení je jako v kostře
 * {@see CommandCards}: stará karta se stáhne pod klíčem odvozeným z klíče volání a pak vznikne nová; když ji řemeslník
 * mezitím vyřídil, nová nevznikne. Kartu pak vyřídí dohoda, nebo čeká na řemeslníka ({@see CardByAgreement}).
 * Pojistka `group_key` (#226) drží jedinou čekající kartu i při souběhu: druhá skončí `already_pending`.
 */
final readonly class ReplacingCard
{
    public function __construct(private Proposals $proposals, private CardByAgreement $agreement) {}

    /** Výsledek nástroje po založení karty `$deferral` pod klíčem skupiny `$group` ({@see CardByAgreement::outcome()}). */
    public function raise(ToolCall $call, ToolRun $run, Deferral $deferral, string $group, string $ready, string $failed): ToolOutcome
    {
        $waiting = CompanyContext::run($run->turn->companyId, fn (): mixed => Proposal::query()->where('group_key', $group)->whereIn('status', ProposalStatus::open())->value('id'));
        if (is_string($waiting) && ! $this->proposals->withdraw($run->actor(), $waiting, "{$run->idempotencyKey}:replaces:{$waiting}")->ok()) {
            return ToolOutcome::error(CommandCards::DECIDED_MEANWHILE);
        }
        $raised = $this->proposals->raise($run->actor(), $run->approval($call, $deferral, $group));

        return $this->agreement->outcome($run, $raised, is_string($waiting) ? CommandCards::REPLACED.' '.$ready : $ready, $failed);
    }
}
