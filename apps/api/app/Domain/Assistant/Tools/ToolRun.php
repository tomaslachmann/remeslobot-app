<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ReplacingCard\ReplacingCard;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;

/**
 * Za jaký tah a s jakým klíčem idempotence se volání nástroje provádí. Klíč je odvozený
 * `turn:{turn_id}:{krok}:{index}` (ADR 0041): stabilní po uložení odpovědi modelu, nezávislý
 * na poskytovateli.
 */
final readonly class ToolRun
{
    public function __construct(
        public AssistantTurn $turn,
        public string $idempotencyKey,
        private Actor $actor,
    ) {}

    /**
     * Zápisový nástroj jde přes `Actions::run` za parťáka tak, jak v tahu jedná režim, pod stropem
     * verdiktu z rozhodnutí brány (#344): akci přísnější, než brána pustila, nebo jiného zákazníka
     * `Actions::run` odmítne.
     */
    public function actor(): Actor
    {
        return $this->actor;
    }

    /**
     * Návrh z volání `$call` v tomto běhu: nese tah, volání a verzi agenta (návrh §1.4) a klíč
     * běhu, nebo `$key` odvozený z něj, takže obnovený tah druhý návrh nezaloží. Jediné místo,
     * kde se návrh z volání nástroje skládá (otázka, schválení, zpráva o provedení). `$groupKey` je klíč
     * pojistky proti opakování (#226), pod kterým smí čekat jen jeden návrh.
     *
     * @param  array<string, mixed>  $payload
     */
    public function proposal(ToolCall $call, string $type, SubjectRef $subject, array $payload, ?string $key = null, ?string $groupKey = null): RaiseProposal
    {
        return new RaiseProposal(
            type: $type,
            subjectType: $subject->type,
            subjectId: $subject->id,
            payload: $payload,
            idempotencyKey: $key ?? $this->idempotencyKey,
            turnId: $this->turn->id,
            toolCallId: $call->id,
            agentVersion: $this->turn->agentVersion,
            groupKey: $groupKey,
        );
    }

    /**
     * Karta schválení z volání `$call`: co řemeslník uvidí a jaký příkaz se po souhlasu provede; s `$groupKey` pod klíčem
     * skupiny ({@see ReplacingCard}).
     */
    public function approval(ToolCall $call, Deferral $deferral, ?string $groupKey = null): RaiseProposal
    {
        return $this->proposal($call, ApprovalType::NAME, $deferral->subject, [
            'text' => $deferral->summary,
            'command' => ['type' => $deferral->command->name, 'input' => $deferral->command->input],
        ], groupKey: $groupKey);
    }
}
