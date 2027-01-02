<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Support\Str;

/**
 * Obnoví otázku, kterou {@see SupersedeProposal} nahradila, když nástupce přestal platit a zavřel se
 * (vrácení přiřazení, #794). Stažený návrh je konečný, proto vznikne nový návrh s obsahem, subjektem,
 * tahem, pořadím a připomínkou původního (už odeslaná se neodešle podruhé); k nástupci se neváže (není to další nahrazení). Obnovit jde jen nahrazenou
 * otázku, jejíž přímý nástupce je stažený: nástupce, který stojí nebo na který se odpovědělo, platí dál.
 * Nový návrh má stejný klíč idempotence i kdyby se příkaz opakoval, druhý nevznikne.
 */
final readonly class RestoreProposal implements Action, Free
{
    /** @param string $closedId konec řetězu nahrazení, který se zavřel; nese poslední připomínku (přebírá ji nástupce po nástupci) */
    public function __construct(public string $predecessorId, public string $successorId, public string $closedId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $prior = Str::isUuid($this->predecessorId) ? Proposal::query()->lockForUpdate()->find($this->predecessorId) : null;
        $successor = Str::isUuid($this->successorId) ? Proposal::query()->lockForUpdate()->find($this->successorId) : null;
        if ($prior === null || $successor === null || $successor->supersedes_id !== $prior->id || $prior->status !== ProposalStatus::Withdrawn) {
            throw new Rejection('invalid_predecessor', 'Obnovit jde jen otázku, kterou nahradil jiný návrh.');
        }
        $closed = Str::isUuid($this->closedId) ? Proposal::query()->find($this->closedId) : null;
        if ($successor->status !== ProposalStatus::Withdrawn || $closed === null || $closed->status !== ProposalStatus::Withdrawn) {
            throw new Rejection('successor_still_valid', 'Nástupce otázky ještě platí.');
        }

        return (new RaiseProposal(
            $prior->type, $prior->subject_type, $prior->subject_id, $prior->payload, "restore:{$successor->id}",
            requiresSignature: $prior->requires_signature, turnId: $prior->turn_id, toolCallId: $prior->tool_call_id,
            agentVersion: $prior->agent_version, groupKey: $prior->group_key,
            about: About::card(),
        ))->insert($context, restored: $prior, remindedAt: $closed->reminded_at);
    }
}
