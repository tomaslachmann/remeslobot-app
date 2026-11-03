<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\Actor;
use LogicException;

/**
 * Rozhodnutí podle třídy rizika za běhu: co se stane s akcí daného typu, když ji chce aktér
 * provést. Třídu bere jen ze statické deklarace typu ({@see RiskClasses}), povolení oblasti
 * z {@see AreaPermissions}. Čte ji brána nástrojů parťáka i `Actions::run` (odmítnutí).
 */
final readonly class RiskPolicy
{
    public function __construct(
        private RiskClasses $classes,
        private AreaPermissions $permissions,
    ) {}

    /**
     * Nejpřísnější rozhodnutí ze tříd, které typ deklaruje.
     *
     * @param  class-string  $type
     * @param  string|null  $personId  zákazník, kterého se akce týká (rozsah povolení oblasti)
     *
     * @throws LogicException typ bez třídy rizika (chyba nasazení; architektonický test ji hlídá)
     */
    public function decide(Actor $actor, string $type, ?string $personId = null): RiskDecision
    {
        $known = null;
        $granted = function () use ($actor, $type, $personId, &$known): bool {
            return $known ??= $this->permissions->granted($actor, $type, $personId);
        };
        $strictest = null;

        foreach ($this->classes->of($type) as $class) {
            $decision = $class->decide($actor, $granted);
            $strictest = $strictest === null || $decision->stricterThan($strictest) ? $decision : $strictest;
        }

        return $strictest ?? throw new LogicException("Typ {$type} nedeklaruje třídu rizika.");
    }
}
