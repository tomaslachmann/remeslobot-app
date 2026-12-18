<?php

namespace App\Domain\Documents\PriceBases;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\VatModes\VatMode;
use App\Support\Registry\Named;

/**
 * Co znamenají ceny položek (CONTEXT: Základ ceny): modul v registru {@see PriceBases}, jméno
 * je uložené v `price_basis`.
 */
interface PriceBasis extends Named
{
    /** Basis pointů v celku: 2100 = 21 %. */
    public const int WHOLE_BP = 10000;

    /**
     * Odmítne režim DPH, ve kterém se takto zadaná cena spočítat nesmí.
     *
     * @throws Rejection
     */
    public function assertAllows(VatMode $mode): void;

    /**
     * DPH ze součtu položek skupiny, half-up od nuly.
     *
     * @throws Rejection když je částka mimo rozsah
     */
    public function vat(int $amount, int $rateBp): int;

    /**
     * Základ daně skupiny.
     *
     * @throws Rejection když je částka mimo rozsah
     */
    public function base(int $amount, int $vat): int;

    /** Je DPH nad cenou položky, takže ji člověku musí cena říct „bez DPH“? */
    public function excludesVat(): bool;

    /** Jak se o cenách s tímto základem mluví: „bez DPH“, nebo „s DPH“ (#526, review #2113 L1). */
    public function spoken(): string;
}
