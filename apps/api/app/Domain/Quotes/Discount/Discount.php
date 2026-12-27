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
    /** Kód odmítnutí: sleva je větší než cena, ze které se odečítá. */
    public const string OVER_PRICE = 'discount_over_price';

    /** Význam slevy: z ceny s DPH. */
    public const string WITH_VAT = 'with_vat';

    /** Význam slevy: ze základu daně. */
    public const string WITHOUT_VAT = 'without_vat';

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
     * @throws Rejection {@see self::OVER_PRICE}
     */
    public function share(ComputedTotals $whole): array;

    /** Cena, ze které se sleva odečítá, v součtech verze. */
    public function price(ComputedTotals $totals): int;

    /** Kolik má {@see self::price()} po slevě přesně vyjít; `null`, když haléře ze zaokrouhlení položek druh nedohání. */
    public function target(ComputedTotals $whole): ?int;

    /** Táž sleva, jak doopravdy vyšla v `$after`; `null`, když z ní nic nezbylo. */
    public function reached(ComputedTotals $whole, ComputedTotals $after): ?self;

    /**
     * Co všechno mohl myslet, kdo slevu řekl a nedodal, jestli je z ceny s DPH: klíč je význam, víc jich je jen u částky.
     *
     * @return non-empty-array<self::WITH_VAT|self::WITHOUT_VAT, self>
     */
    public function meanings(): array;

    /** Poloviční sleva pro volby na kartě; `null`, když vyjde nula. */
    public function half(): ?self;

    /** K vyslovení: „10 %“, „500 Kč“. */
    public function spoken(): string;
}
