<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\Actions\UpdateStepResult;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;

/**
 * Zprávy parťáka zákazníkovi v deníku (CONTEXT: Krok; ADR 0033: každá zpráva od parťáka je
 * krok s původem): odeslaná zpráva je „udělal“, zpráva, kterou dispečer před odesláním stáhl
 * (strop, přeověření, stáří), „zahodil“. Výsledek kroku nese zprávu, její původ a důvod; text
 * ne. Klíč je odvozený ze zprávy, takže se krok nezapíše dvakrát.
 *
 * Schválená odpověď (zpráva s návrhem) má jediný krok, ten, který zapsal exekutor návrhu
 * („odpověděl zákazníkovi“); mění se jen jeho stav: odesláno, vráceno, neodešlo (rozhodnutí
 * zakladatele 3. 11. 2026: „Jeden krok se stavem“).
 */
final readonly class MessageSteps
{
    public function __construct(private Steps $steps) {}

    public function sent(RoomMessage $message, string $invocationId): Result
    {
        return $this->record($message->company_id, StepKind::Did, $message->proposal_id, [
            'message_id' => $message->id,
            'room_id' => $message->room_id,
            'initiated_by' => $message->initiated_by?->value,
            'status' => OutboundStatus::Sent->value,
        ], $invocationId, "outbound:{$message->id}:{$message->attempt}:step");
    }

    public function withdrawn(RoomMessage $message, string $invocationId, string $reason): Result
    {
        return $this->record($message->company_id, StepKind::Discarded, $message->proposal_id, [
            'message_id' => $message->id,
            'room_id' => $message->room_id,
            'initiated_by' => $message->initiated_by?->value,
            'status' => OutboundStatus::Withdrawn->value,
            'reason' => $reason,
        ], $invocationId, "outbound:{$message->id}:withdrawn:step");
    }

    /** Stav schválené odpovědi v kroku exekutora návrhu; krok chybí = návrh ještě nevyřízen, nic. */
    public function replied(RoomMessage $message, OutboundStatus $status): ?Result
    {
        $stepId = $message->proposal_id === null ? null : AssistantStep::query()
            ->where('proposal_id', $message->proposal_id)->where('kind', StepKind::Did)->value('id');

        return is_string($stepId) ? $this->steps->update(
            Actor::system($message->company_id),
            new UpdateStepResult($stepId, ['message_id' => $message->id, 'status' => $status->value, 'status_reason' => $message->status_reason]),
            "outbound:{$message->id}:{$message->attempt}:{$status->value}:step",
        ) : null;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function record(string $companyId, StepKind $kind, ?string $proposalId, array $result, string $invocationId, string $key): Result
    {
        return $this->steps->record(Actor::system($companyId), new RecordStep($kind, $proposalId, result: $result, actionInvocationId: $invocationId), $key);
    }
}
