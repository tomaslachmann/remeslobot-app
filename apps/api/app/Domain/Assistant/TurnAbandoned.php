<?php

namespace App\Domain\Assistant;

use RuntimeException;

/**
 * Synchronní tah mezitím ukončil jiný požadavek téhož subjektu jako opuštěný
 * ({@see StructuredTurns::abandon()}): zámek subjektu vypršel a tah převzal novější. Výsledek
 * tohoto tahu se nezapíše; volající ho zahodí.
 */
final class TurnAbandoned extends RuntimeException
{
    public function __construct(public readonly string $turnId)
    {
        parent::__construct("Tah {$turnId} mezitím převzal jiný požadavek.");
    }
}
