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
 * neodešlo, staženo (rozhodnutí zakladatele 3. 11. 2026: „Jeden krok se stavem“). Schválená odpověď
 * (zpráva s návrhem) ho má od exekutora návrhu („odpověděl zákazníkovi“). Zpráva, kterou Bára pošle
 * sama bez návrhu, ho dostane hned při zařazení a s ním záznam v rozhovoru řemeslníka, za kterého Bára
 * jedná: uvidí ji v Dnech i v deníku a může ji vrátit, dokud neodešla (zakladatel 10. 11. 2026 v #291:
 * „Zapsat do rozhovoru“). Když ji dispečer před odesláním stáhne (strop, přeověření, stáří), změní se
 * jen stav kroku a důvod je u něj, druhý krok „zahodil“ nevzniká (manažer v #291, 1. kolo recenze #982).
 */
final readonly class MessageSteps
{
    public function __construct(private Steps $steps, private StepEntries $entries) {}

    /**
     * Bára zařadila zprávu bez návrhu: krok „udělal“ se stavem `queued` a jeho místo v rozhovoru. Zprávu
     * bez návrhu nezakládá tah žádného člena (odpověď v rozhovoru se zákazníkem, připomínka a potvrzení
     * termínu), proto jedná za vlastníka firmy ({@see StepEntries::place()}).
     */
    public function queued(RoomMessage $message, string $invocationId): void
    {
        if ($message->author_kind !== AuthorKind::Assistant || $message->proposal_id !== null) {
            return;
        }
        $step = $this->steps->record(Actor::system($message->company_id), new RecordStep(StepKind::Did, result: [
            'message_id' => $message->id,
            'room_id' => $message->room_id,
            'initiated_by' => $message->initiated_by?->value,
            'status' => OutboundStatus::Queued->value,
        ], actionInvocationId: $invocationId), self::queuedKey($message));
        $stepId = $step->data['step_id'] ?? null;

        if (is_string($stepId)) {
            $this->entries->place($message->company_id, null, $stepId);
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
        // Zpráva s návrhem má krok od exekutora i tehdy, když je podle diktátu řemeslníkova (#1211); „Píšu sám“ ho nemá.
        if (($message->author_kind !== AuthorKind::Assistant && $message->proposal_id === null) || $status === OutboundStatus::Dispatching) {
            return;
        }
        // Krok chybí (zpráva zařazená dřív, než ho zařazení zapisovalo; návrh bez kroku exekutora): nic.
        $stepId = $message->proposal_id === null
            ? $this->steps->recordedUnder(Actor::system($message->company_id), self::queuedKey($message))
            : $this->steps->ofProposal($message->proposal_id);

        if ($stepId !== null) {
            $this->steps->update(
                Actor::system($message->company_id),
                new UpdateStepResult($stepId, ['message_id' => $message->id, 'status' => $status->value, 'status_reason' => $reason]),
                "outbound:{$message->id}:{$attempt}:{$status->value}:step_status",
            );
        }
    }

    private static function queuedKey(RoomMessage $message): string
    {
        return "outbound:{$message->id}:queued:step";
    }
}
