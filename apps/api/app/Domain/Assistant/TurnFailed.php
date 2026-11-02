<?php

namespace App\Domain\Assistant;

use RuntimeException;
use Throwable;

/**
 * Běh tahu selhal výjimkou: nese, který tah a v kolikátém pokusu (`attempts`), aby ho po
 * vyčerpání pokusů jobu ukončil jen {@see RecoverAssistantTurn} a jen tento, když pořád běží
 * v tomtéž pokusu. Nový nebo převzatý tah tak neukončí.
 */
final class TurnFailed extends RuntimeException
{
    public function __construct(
        public readonly string $turnId,
        public readonly int $attempt,
        Throwable $previous,
    ) {
        parent::__construct("Tah {$turnId} (pokus {$attempt}) selhal: {$previous->getMessage()}", previous: $previous);
    }
}
