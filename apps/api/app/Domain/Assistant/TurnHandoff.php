<?php

namespace App\Domain\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;

/**
 * Předání řemeslníkovi (CONTEXT: Předání; #31): co parťák sám nezvládl, dostane řemeslník jako
 * otázku s obsahem předání do subjektu, za parťáka. Obsah jsou jen odkazy (rozsah vstupů,
 * čekající nástroje) a kód důvodu, žádný text. Jediné místo, které předání skládá.
 *
 * Každé předání má vlastní klíč a vznikne nejvýš jednou. Když pod klíčem už předání je (založil
 * ho dřívější pokus, třeba s jiným důvodem), bere se jako hotové: řemeslník už ví a druhé
 * předání by klíč odmítl.
 */
final readonly class TurnHandoff
{
    public function __construct(
        private Proposals $proposals,
        private TurnSubjects $subjects,
        private TurnJournal $journal,
    ) {}

    /**
     * Předání z tahu (klíč `turn:{turn_id}:handoff`). Vrátí ID návrhu.
     *
     * @param  list<array{reply_seq: int, tool_index: int, tool_name: string}>  $pendingTools
     */
    public function ask(AssistantTurn $turn, FallbackReason $reason, bool $customerNotified, array $pendingTools): string
    {
        $key = TurnKey::handoff($turn->id);
        $proposalId = $this->existing($turn->companyId, $key) ?? $this->raise(
            $turn->companyId, $turn->subjectType, $turn->subjectId, $key,
            $this->refs($reason, $turn->afterInputId, $turn->lastInputId, $pendingTools, $customerNotified),
            $turn->id, $turn->agentVersion,
        );

        if (! $this->journal->steps($turn)->hasProposal($proposalId)) {
            $this->journal->recordProposal($turn, $proposalId);
        }

        return $proposalId;
    }

    /**
     * Poslední pojistka, když plné předání tahu založit nejde: jen důvod a rozsah vstupů, pod
     * vlastním klíčem (`turn:{turn_id}:handoff:last-resort`), bez kroku tahu.
     */
    public function lastResort(AssistantTurn $turn, FallbackReason $reason): string
    {
        $key = TurnKey::lastResort($turn->id);

        return $this->existing($turn->companyId, $key) ?? $this->raise(
            $turn->companyId, $turn->subjectType, $turn->subjectId, $key,
            $this->refs($reason, $turn->afterInputId, $turn->lastInputId, [], false),
            $turn->id, $turn->agentVersion,
        );
    }

    /**
     * Předání vstupů, na které tah ani nezačal (`inputs:{last_input_id}:handoff`). Vrátí, jestli
     * vzniklo teď; `false` = tyto vstupy už předané byly.
     */
    public function inputs(string $companyId, string $subjectType, string $subjectId, ?string $afterInputId, string $lastInputId, FallbackReason $reason): bool
    {
        $key = TurnKey::inputsHandoff($lastInputId);

        if ($this->existing($companyId, $key) !== null) {
            return false;
        }
        $this->raise($companyId, $subjectType, $subjectId, $key, $this->refs($reason, $afterInputId, $lastInputId, [], false));

        return true;
    }

    private function existing(string $companyId, string $key): ?string
    {
        $id = CompanyContext::run($companyId, fn () => Proposal::query()->where('idempotency_key', $key)->value('id'));

        return is_string($id) ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $handoff
     */
    private function raise(string $companyId, string $subjectType, string $subjectId, string $key, array $handoff, ?string $turnId = null, ?string $agentVersion = null): string
    {
        $result = $this->proposals->raise(Actor::assistant($companyId), new RaiseProposal(
            type: QuestionType::NAME,
            subjectType: $this->subjects->get($subjectType)->proposalSubject(),
            subjectId: $subjectId,
            payload: ['handoff' => $handoff],
            idempotencyKey: $key,
            turnId: $turnId,
            agentVersion: $agentVersion,
        ));
        $proposalId = $result->data['proposal_id'] ?? null;

        return $result->ok() && is_string($proposalId)
            ? $proposalId
            : throw new RuntimeException("Předání řemeslníkovi ({$key}) nešlo založit: {$result->reason}.");
    }

    /**
     * @param  list<array{reply_seq: int, tool_index: int, tool_name: string}>  $pendingTools
     * @return array<string, mixed>
     */
    private function refs(FallbackReason $reason, ?string $afterInputId, string $lastInputId, array $pendingTools, bool $customerNotified): array
    {
        return [
            'reason' => $reason->value,
            'after_input_id' => $afterInputId,
            'last_input_id' => $lastInputId,
            'pending_tools' => $pendingTools,
            'customer_notified' => $customerNotified,
        ];
    }
}
