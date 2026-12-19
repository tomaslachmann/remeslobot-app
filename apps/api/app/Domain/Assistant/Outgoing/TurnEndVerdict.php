<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\TurnFinish;
use LogicException;

/**
 * Verdikt nad textem na konci tahu (#1717), jak ho potřebuje režim ({@see TurnMode::finish()}): text, který odejde,
 * nebo odpověď vrácená Báře s výtkou ({@see TurnFinish::retry()}). Text na konci tahu není volání nástroje, takže
 * výsledek pro model nikam nejde: neúspěch s dalším pokusem je výtka, vyčerpané pokusy záloha kanálu.
 */
final readonly class TurnEndVerdict
{
    /**
     * Text, který odejde, nebo vrácení odpovědi Báře. Pokusy u konce tahu dojdou jen na nálezu nad návrhem
     * ({@see OutgoingText::judge()}), takže záloha je ve verdiktu; kanál konce tahu bez zálohy je chyba nastavení.
     */
    public static function of(Verdict $verdict): string|TurnFinish
    {
        if ($verdict->draft !== null) {
            return $verdict->draft->text;
        }
        $outcome = $verdict->outcome();
        if (! $outcome->endsTurn) {
            return TurnFinish::retry($outcome->text, namedOnly: $verdict->namedOnly);
        }

        return $verdict->fallback ?? throw new LogicException('Kanál textu na konci tahu nemá zálohu: řemeslník by dostal prázdnou odpověď.');
    }
}
