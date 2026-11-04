<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\Actions\UpdateStepResult;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;

/**
 * Zprávy parťáka zákazníkovi v deníku (CONTEXT: Krok; ADR 0033: každá zpráva od parťáka je
 * krok s původem): odeslaná zpráva je „udělal“, zpráva, kterou dispečer před odesláním stáhl
 * (strop, přeověření, stáří), „zahodil“. Výsledek kroku nese zprávu, její původ a důvod; text
 * ne. Klíč je odvozený ze zprávy, takže se krok nezapíše dvakrát. Zpráva, kterou řemeslník
 * napsal sám (#180), krok nemá: parťák ji neudělal.
 *
 * Schválená odpověď (zpráva s návrhem) má jediný krok, ten, který zapsal exekutor návrhu
 * („odpověděl zákazníkovi“); mění se jen jeho stav: odesláno, vráceno, neodešlo (rozhodnutí
 * zakladatele 3. 11. 2026: „Jeden krok se stavem“).
 */
final readonly class MessageSteps
{
    public function __construct(private Steps $steps) {}

    /**
     * Krok ke změně stavu zprávy: stav, pokus a důvod jsou z události změny, ne z aktuální zprávy
     * (konzument může zaostat). Klíč nese pokus, ať se zpráva, která se po souhlasu řemeslníka
     * vrátila do fronty, může stáhnout nebo odeslat znovu bez konfliktu klíče (review #186, kolo 2).
     */
    public function changed(RoomMessage $message, OutboundStatus $status, int $attempt, ?string $reason, string $invocationId): ?Result
    {
        // Zprávu, kterou řemeslník napsal sám (#180), parťák neudělal: krok deníku nemá.
        if ($message->author_kind !== AuthorKind::Assistant) {
            return null;
        }
        if ($message->proposal_id !== null) {
            return $this->replied($message, $status, $attempt, $reason);
        }
        $kind = match ($status) {
            OutboundStatus::Sent => StepKind::Did,
            OutboundStatus::Withdrawn => StepKind::Discarded,
            default => null,
        };

        return $kind === null ? null : $this->steps->record(Actor::system($message->company_id), new RecordStep($kind, result: [
            'message_id' => $message->id,
            'room_id' => $message->room_id,
            'initiated_by' => $message->initiated_by?->value,
            'status' => $status->value,
            ...($status === OutboundStatus::Withdrawn ? ['reason' => $reason ?? 'unknown'] : []),
        ], actionInvocationId: $invocationId), "outbound:{$message->id}:{$attempt}:{$status->value}:step");
    }

    /** Stav schválené odpovědi v kroku exekutora návrhu; převzetí ho nemění, krok chybí = nic. */
    private function replied(RoomMessage $message, OutboundStatus $status, int $attempt, ?string $reason): ?Result
    {
        $stepId = $status === OutboundStatus::Dispatching ? null : $this->steps->ofProposal((string) $message->proposal_id);

        return $stepId === null ? null : $this->steps->update(
            Actor::system($message->company_id),
            new UpdateStepResult($stepId, ['message_id' => $message->id, 'status' => $status->value, 'status_reason' => $reason]),
            "outbound:{$message->id}:{$attempt}:{$status->value}:step",
        );
    }
}
