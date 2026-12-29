<?php

namespace App\Domain\Actions\Targets;

use Illuminate\Database\Eloquent\ModelNotFoundException;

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
     * Prázdný seznam znamená „týká se celé firmy“: rozhodují jen dohody firmy a její povolení akci pustí. Akce, která
     * svůj záznam ve firmě nenajde, proto vyhodí výjimku a nikdy nevrátí `[]`.
     *
     *
     * @return list<Target>
     *
     * @throws ModelNotFoundException cizí nebo neexistující záznam (404, jako akce sama)
     */
    public function targets(): array;
}
