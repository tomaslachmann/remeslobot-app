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
}
