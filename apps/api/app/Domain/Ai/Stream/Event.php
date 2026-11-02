<?php

namespace App\Domain\Ai\Stream;

/**
 * Událost streamu odpovědi modelu, jak ji port posílá do `$onEvent`. Slovník událostí je jeden
 * pro port, tah i gateway: `packages/contracts/udalosti/model.json`.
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
