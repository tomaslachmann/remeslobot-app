<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;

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
    ) {}

    /** Zápisový nástroj jde přes `Actions::run` za parťáka firmy tahu. */
    public function actor(): Actor
    {
        return Actor::assistant($this->turn->companyId);
    }
}
