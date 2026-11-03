<?php

namespace App\Domain\Actions;

/**
 * Port na členství ve firmě z kontextu: je uživatel jejím aktivním členem? `Actions::run` se ptá
 * u parťáka za uživatele ({@see Actor::assistantFor()}), protože jeho tah běží asynchronně a člena
 * mohli mezitím odebrat; řemeslníka ověří HTTP vrstva u každého požadavku.
 */
interface ActiveMembers
{
    public function isActive(string $userId): bool;
}
