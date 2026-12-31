<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Actions\Targets\Effect;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr oblastí akcí ({@see ActionArea}, pod {@see ActionsServiceProvider::ACTION_AREAS}), podle vzoru
 * {@see RiskClasses::of()}: oblast typu je ta, jejíž značku typ implementuje.
 *
 * Typ bez oblasti povolení oblasti nedostane a rozhodne o něm jeho třída rizika jako bez povolení (#1613, zúžení
 * 5. 12. 2026). Akce na povolení to deklaruje výslovně značkou {@see WithoutArea}; architektonický test hlídá, že každá
 * akce na povolení deklaruje oblast, nebo „bez oblasti“.
 *
 * @extends NamedRegistry<ActionArea>
 */
final class ActionAreas extends NamedRegistry
{
    /**
     * Oblast, kterou typ deklaruje, nebo `null` (typ bez oblasti).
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

    /**
     * Oblasti, které deklaruje aspoň jeden typ (oblast má značku). Povolení oblasti bez značky nic nepustí.
     *
     * @return list<string>
     */
    public function declared(): array
    {
        return array_values(array_map(fn (ActionArea $area) => $area->name(), array_filter($this->all(), fn (ActionArea $area) => $area->markers() !== [])));
    }

    /**
     * Účinky toho, co povolení oblasti `$area` pouští: zpráva ven, a má-li oblast akce, které nic neposílají
     * ({@see ActsInternally}), i zápis.
     *
     * @return list<Effect>
     */
    public function effects(string $area): array
    {
        $internal = array_any($this->get($area)->markers(), fn (string $marker): bool => is_a($marker, ActsInternally::class, true));

        return $internal ? [Effect::Outward, Effect::Internal] : [Effect::Outward];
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
