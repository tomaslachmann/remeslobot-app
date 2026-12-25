<?php

namespace App\Domain\Ai\Stream;

/**
 * Událost streamu odpovědi modelu, jak ji port posílá do `$onEvent`. Slovník událostí je jeden
 * pro port, tah i gateway: `packages/contracts/events/model.json`.
 * Výjimkou je `restarted` (pokus začíná znovu): zůstává uvnitř API a do slovníku ani ke gateway nejde.
 */
interface Event
{
    /**
     * Událost ve tvaru slovníku událostí (`type` a pole události).
     *
     * @return array<string, string|int>
     */
    public function payload(): array;
}
