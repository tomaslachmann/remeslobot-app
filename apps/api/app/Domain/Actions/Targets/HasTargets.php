<?php

namespace App\Domain\Actions\Targets;

/**
 * Akce, která sama deklaruje svůj skutečný účinek pro rozhodnutí dohod (ADR 0051, invariant 1): koho se dotkne a čeho
 * se týká. Nový druh entity nebo nová akce tak nemění bránu ani jádro dohod.
 */
interface HasTargets
{
    public function effect(): Effect;

    /**
     * Entity, kterých se akce týká, z agregátu načteného ve firmě akce, nikdy ze vstupu, který by mohl tvrdit model.
     *
     * @return list<Target>
     */
    public function targets(): array;
}
