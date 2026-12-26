<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\ComputedTotals;

/**
 * Sleva z celé nabídky: druh (procenta, koruny) je modul v {@see Discounts}. Druh říká jen, jakou část cen nechá a o kolik
 * ho výsledek míjí; ceny položek z toho počítá jediné místo ({@see DiscountedTotals}), které se podle druhu nevětví.
 */
interface Discount
{
    /** Pole, pod kterým slevu nesou volby na kartě a vstup příkazu; žádost zákazníka má před ním `requested_`. */
    public static function field(): string;

    /** Sleva z uložené hodnoty pole {@see self::field()}; `null`, když hodnota není v mezích druhu. */
    public static function from(int $value): ?self;

    /** Hodnota pole {@see self::field()}. */
    public function value(): int;

    /**
     * Jaká část ceny zůstane: každá cena se vynásobí prvním číslem a vydělí druhým. `$whole` jsou součty před slevou.
     *
     * @return array{int, int}
     *
     * @throws Rejection když je sleva větší než cena
     */
    public function share(ComputedTotals $whole): array;

    /** O kolik haléřů má být cena po slevě vyšší, než je `$after`; 0 = sleva vyšla přesně. */
    public function missing(ComputedTotals $whole, ComputedTotals $after): int;

    /** Táž sleva, jak doopravdy vyšla v `$after`; `null`, když z ní nic nezbylo. */
    public function reached(ComputedTotals $whole, ComputedTotals $after): ?self;

    /** Poloviční sleva pro volby na kartě; `null`, když vyjde nula. */
    public function half(): ?self;

    /** K vyslovení: „10 %“, „500 Kč“. */
    public function spoken(): string;
}
