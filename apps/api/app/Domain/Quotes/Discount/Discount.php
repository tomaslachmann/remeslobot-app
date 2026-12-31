<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\RecapRow;

/**
 * Druh slevy z nabídky (procenta, koruny): modul v {@see Discounts}. Sleva je vždycky řádek nabídky se zápornou
 * částkou, do cen položek se nerozpočítává (zakladatel 27. 12. 2026, #2444). Druh říká jen, z jaké ceny se odečítá
 * a o kolik má ta cena klesnout; řádky z toho počítá jediné místo ({@see DiscountLines}), které se podle druhu nevětví.
 */
interface Discount
{
    /** Kód odmítnutí: sleva je větší než cena, ze které se odečítá. */
    public const string OVER_PRICE = 'discount_over_price';

    /** Význam slevy: z ceny s DPH. */
    public const string WITH_VAT = 'with_vat';

    /** Význam slevy: ze základu daně. */
    public const string WITHOUT_VAT = 'without_vat';

    /** Pole, pod kterým slevu nesou volby na kartě, vstup příkazu a verze nabídky; žádost zákazníka má před ním `requested_`. */
    public static function field(): string;

    /** Sleva z uložené hodnoty pole {@see self::field()}; `null`, když hodnota není v mezích druhu. */
    public static function from(int $value): ?self;

    /** Hodnota pole {@see self::field()}. */
    public function value(): int;

    /**
     * Cena skupiny rekapitulace, ze které se sleva odečítá: `$entered` je součet řádků skupiny, jak je zadává základ ceny,
     * `$row` její řádek rekapitulace.
     */
    public function price(int $entered, RecapRow $row): int;

    /**
     * O kolik má cena `$price` ({@see self::price()} přes všechny skupiny, na které sleva platí) klesnout. `$spoken` je
     * sleva i s tím, na co je, pro větu odmítnutí („500 Kč na položku „Montáž““).
     *
     * @throws Rejection {@see self::OVER_PRICE}
     */
    public function reduction(int $price, string $spoken): int;

    /**
     * Co všechno může sleva téže hodnoty znamenat podle toho, jestli je z ceny s DPH: klíč je význam, víc jich je jen
     * u částky.
     *
     * @return non-empty-array<self::WITH_VAT|self::WITHOUT_VAT, self>
     */
    public function meanings(): array;

    /** Je to pevná částka, která se dá jen jednou (koruny), ne podíl z ceny každého dokladu (procenta)? */
    public function fixed(): bool;

    /**
     * Táž sleva, ze které na další doklad zbývá `$left`; `null`, když nic. Sleva, která se opakuje ({@see self::fixed()} je
     * `false`), zůstane celá.
     */
    public function reducedTo(int $left): ?self;

    /** Který z {@see self::meanings()} je tahle sleva. */
    public function meaning(): string;

    /** Poloviční sleva pro volby na kartě; `null`, když vyjde nula. */
    public function half(): ?self;

    /** K vyslovení: „10 %“, „500 Kč“, „500 Kč bez DPH“. */
    public function spoken(): string;

    /** V názvu řádku slevy; `$taxed` = nabídka má DPH, takže částka říká, jestli je s ní: „10 %“, „500 Kč“, „500 Kč s DPH“. */
    public function label(bool $taxed): string;
}
