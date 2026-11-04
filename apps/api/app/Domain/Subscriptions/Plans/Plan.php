<?php

namespace App\Domain\Subscriptions\Plans;

use App\Support\Registry\Named;

/**
 * Tarif (CONTEXT: Tarif): co firma za předplatné dostane. Modul v registru {@see Plans};
 * jádro předplatného se podle tarifu nevětví.
 */
interface Plan extends Named
{
    /** Minuty hlasu v ceně za placené období. */
    public function includedMinutes(): int;

    /**
     * Cenové body tarifu: měsíční cena v haléřích bez DPH. Obsah tarifu je ve všech bodech stejný,
     * mění se jen cena.
     *
     * @return non-empty-list<positive-int>
     */
    public function pricePoints(): array;

    /** Výchozí strop doplatku nad minuty v ceně, v haléřích za období. */
    public function defaultOverageCap(): int;
}
