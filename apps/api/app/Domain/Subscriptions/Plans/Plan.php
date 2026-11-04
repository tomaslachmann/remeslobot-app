<?php

namespace App\Domain\Subscriptions\Plans;

use App\Support\Registry\Named;

/**
 * Tarif (CONTEXT: Tarif): co firma za předplatné dostane. Modul v registru {@see Plans};
 * jádro předplatného se podle tarifu nevětví.
 *
 * TODO(#321): minuty hlasu v ceně tarifu (100 za kalendářní měsíc, vize §9) přidá #321, které
 * je zapíše a počítá. Měsíc minut je nezávislý na období platby: i při roční platbě se minuty
 * nulují každý měsíc.
 */
interface Plan extends Named
{
    /**
     * Cenové body tarifu: měsíční cena v haléřích bez DPH. Obsah tarifu je ve všech bodech stejný,
     * mění se jen cena.
     *
     * @return non-empty-list<positive-int>
     */
    public function pricePoints(): array;

    /** Výchozí měsíční strop doplatku nad minuty v ceně, v haléřích (`cena-pilotu.md` §5.1). */
    public function defaultOverageCap(): int;
}
