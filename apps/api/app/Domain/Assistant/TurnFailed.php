<?php

namespace App\Domain\Assistant;

use App\Domain\Ai\ModelFailed;
use RuntimeException;
use Throwable;

/**
 * Běh tahu selhal výjimkou: nese, který tah a v kolikátém pokusu (`attempts`), aby ho po
 * vyčerpání pokusů jobu ukončil jen {@see RecoverAssistantTurn} a jen tento, když pořád běží
 * v tomtéž pokusu. Nový nebo převzatý tah tak neukončí.
 */
final class TurnFailed extends RuntimeException
{
    /** Selhal tah proto, že model teď neodpovídá ({@see ModelFailed::$unavailable}, #83)? Pak úklid tah odloží, neukončí. */
    public readonly bool $modelUnavailable;

    public function __construct(
        public readonly string $turnId,
        public readonly int $attempt,
        Throwable $previous,
    ) {
        $this->modelUnavailable = self::unavailable($previous);
        parent::__construct("Tah {$turnId} (pokus {$attempt}) selhal: {$previous->getMessage()}", previous: $previous);
    }

    /** Výpadek modelu je příčina sama nebo kterákoli, kterou nese jako předchozí (volání stranou uvnitř nástroje). */
    private static function unavailable(Throwable $failure): bool
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ModelFailed && $cause->unavailable) {
                return true;
            }
        }

        return false;
    }
}
