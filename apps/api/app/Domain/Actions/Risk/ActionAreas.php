<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\ActionsServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr oblastí akcí ({@see ActionArea}, pod {@see ActionsServiceProvider::ACTION_AREAS}), podle vzoru
 * {@see RiskClasses::of()}: oblast typu je ta, jejíž značku typ implementuje.
 *
 * Typ bez deklarace oblast nemá a povolení oblasti nedostane, parťák se u něj dál zeptá (#1613, zúžení 5. 12. 2026).
 * TODO(#1612): zařadit ostatní akce s `ConfirmUntilGranted` a `RequestUntilGranted`, nebo je výslovně nechat bez oblasti.
 *
 * @extends NamedRegistry<ActionArea>
 */
final class ActionAreas extends NamedRegistry
{
    /**
     * Oblast, kterou typ deklaruje, nebo `null` (typ bez oblasti).
     *
     * @param  class-string  $type
     *
     * @throws LogicException typ deklaruje dvě oblasti (chyba deklarace; architektonický test ji hlídá)
     */
    public function of(string $type): ?ActionArea
    {
        $areas = array_values(array_filter($this->all(), fn (ActionArea $area) => array_filter(
            $area->markers(),
            fn (string $marker) => is_a($type, $marker, true),
        ) !== []));

        if (count($areas) > 1) {
            throw new LogicException("Typ {$type} deklaruje víc oblastí.");
        }

        return $areas[0] ?? null;
    }

    protected function kind(): string
    {
        return 'Oblast akce';
    }

    protected function type(): string
    {
        return ActionArea::class;
    }
}
