<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actor;
use App\Domain\Conversation\Kinds\StepRef\StepEntries;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\Actions\UpdateStepResult;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;

/**
 * Zprávy parťáka zákazníkovi v deníku (CONTEXT: Krok; ADR 0033: každá zpráva od parťáka je
 * krok s původem). Výsledek kroku nese zprávu, její původ a stav, ne text. Klíč je odvozený ze
 * zprávy, takže se krok nezapíše dvakrát. Zpráva, kterou řemeslník napsal sám (#180), krok nemá:
 * parťák ji neudělal.
 *
 * Každá zpráva parťáka má jeden krok „udělal“, kterému se mění jen stav: zařazeno, odesláno, vráceno,
 * neodešlo (rozhodnutí zakladatele 3. 11. 2026: „Jeden krok se stavem“). Schválená odpověď (zpráva
 * s návrhem) ho má od exekutora návrhu („odpověděl zákazníkovi“). Zpráva, kterou Bára pošle sama bez
 * návrhu, ho dostane hned při zařazení a s ním záznam v rozhovoru řemeslníka, za kterého Bára jedná:
 * uvidí ji v Dnech i v deníku a může ji vrátit, dokud neodešla (zakladatel 10. 11. 2026 v #291: „Zapsat
 * do rozhovoru“). Když ji dispečer před odesláním stáhne (strop, přeověření, stáří), je to navíc krok
 * „zahodil“ s důvodem, u každého pokusu zvlášť.
 */
final readonly class MessageSteps
{
    public function __construct(private Steps $steps, private StepEntries $entries) {}

    /** Bára zařadila zprávu bez návrhu: krok „udělal“ se stavem `queued`. */
    public function queued(RoomMessage $message, string $invocationId): void
    {
        if ($message->author_kind === AuthorKind::Assistant && $message->proposal_id === null) {
            $this->record($message, StepKind::Did, ['status' => OutboundStatus::Queued->value], $invocationId, "outbound:{$message->id}:queued:step");
        }
    }

    /**
     * Krok ke změně stavu zprávy: stav, pokus a důvod jsou z události změny, ne z aktuální zprávy
     * (konzument může zaostat). Klíč nese pokus, ať se zpráva, která se po souhlasu řemeslníka
     * vrátila do fronty, může stáhnout nebo odeslat znovu bez konfliktu klíče (review #186, kolo 2).
     * Převzetí k odeslání stav kroku nemění.
     */
    public function changed(RoomMessage $message, OutboundStatus $status, int $attempt, ?string $reason, string $invocationId): void
    {
        if ($message->author_kind !== AuthorKind::Assistant || $status === OutboundStatus::Dispatching) {
            return;
        }
        $key = "outbound:{$message->id}:{$attempt}:{$status->value}";
        if ($status === OutboundStatus::Withdrawn && $message->proposal_id === null) {
            $this->record($message, StepKind::Discarded, ['status' => $status->value, 'reason' => $reason ?? 'unknown'], $invocationId, "{$key}:step");
        }
        // Krok chybí (zpráva zařazená dřív, než ho zařazení zapisovalo; návrh bez kroku exekutora): nic.
        $stepId = $message->proposal_id === null ? $this->steps->ofMessage($message->id) : $this->steps->ofProposal($message->proposal_id);

        if ($stepId !== null) {
            $this->steps->update(
                Actor::system($message->company_id),
                new UpdateStepResult($stepId, ['message_id' => $message->id, 'status' => $status->value, 'status_reason' => $reason]),
                "{$key}:step_status",
            );
        }
    }

    /**
     * Krok zprávy bez návrhu a jeho místo v rozhovoru řemeslníka, za kterého Bára jedná. Zprávu bez
     * návrhu nezakládá tah žádného člena (odpověď v rozhovoru se zákazníkem, připomínka a potvrzení
     * termínu), proto jedná za vlastníka firmy ({@see StepEntries::place()}).
     *
     * @param  array<string, mixed>  $state
     */
    private function record(RoomMessage $message, StepKind $kind, array $state, string $invocationId, string $key): void
    {
        $step = $this->steps->record(Actor::system($message->company_id), new RecordStep($kind, result: [
            'message_id' => $message->id,
            'room_id' => $message->room_id,
            'initiated_by' => $message->initiated_by?->value,
            ...$state,
        ], actionInvocationId: $invocationId), $key);
        $stepId = $step->data['step_id'] ?? null;

        if (is_string($stepId)) {
            $this->entries->place($message->company_id, null, $stepId);
        }
    }
}
