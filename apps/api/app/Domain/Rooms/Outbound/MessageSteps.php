<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;

/**
 * Zprávy parťáka zákazníkovi v deníku (CONTEXT: Krok; ADR 0033: každá zpráva od parťáka je
 * krok s původem): odeslaná zpráva je „udělal“, zpráva, kterou zastavila pevná hranice nebo
 * přeověření, „zahodil“. Výsledek kroku nese zprávu, její původ a důvod; text ne. Klíč je
 * odvozený ze zprávy nebo záznamu příkazu, takže se krok nezapíše dvakrát.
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

    /** Pevná hranice zprávu odmítla dřív, než vznikla; krok odkazuje na záznam příkazu. */
    public function refused(string $companyId, string $roomId, Result $refusal, string $initiatedBy): Result
    {
        return $this->record($companyId, StepKind::Discarded, null, [
            'room_id' => $roomId,
            'initiated_by' => $initiatedBy,
            'outcome' => $refusal->outcome->value,
            'reason' => $refusal->reason,
        ], $refusal->invocationId, "outbound:refused:{$refusal->invocationId}:step");
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function record(string $companyId, StepKind $kind, ?string $proposalId, array $result, string $invocationId, string $key): Result
    {
        return $this->steps->record(Actor::system($companyId), new RecordStep($kind, $proposalId, result: $result, actionInvocationId: $invocationId), $key);
    }
}
