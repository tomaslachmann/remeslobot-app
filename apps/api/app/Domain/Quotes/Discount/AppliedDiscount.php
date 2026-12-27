<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Quotes\Discount\Targets\DiscountTarget;
use App\Domain\Quotes\Discount\Targets\Targets;

/**
 * Sleva, jak ji řemeslník řekl a verze nabídky si ji drží (`quote_revisions.discounts`): kolik ({@see Discount})
 * a na co ({@see DiscountTarget}). Řádky slevy z ní při každém zápisu verze dopočítá kód ({@see DiscountLines}), takže
 * po úpravě položek koruny zůstanou a procenta se přepočtou.
 */
final readonly class AppliedDiscount
{
    public function __construct(public Discount $discount, public DiscountTarget $target) {}

    /**
     * Sleva z uloženého tvaru; `null`, když ji z něj nejde přečíst.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function from(array $stored): ?self
    {
        $vat = $stored['vat'] ?? null;
        $discount = is_string($vat) ? Discounts::of($stored)?->meanings()[$vat] ?? null : null;
        $target = Targets::of($stored);

        return $discount === null || $target === null ? null : new self($discount, $target);
    }

    /** @return array<string, int|string> tvar k uložení */
    public function data(): array
    {
        return [...Discounts::data($this->discount), 'vat' => $this->discount->meaning(), ...Targets::data($this->target)];
    }

    /** Název řádku slevy; `$taxed` = nabídka má DPH. */
    public function title(bool $taxed): string
    {
        return $this->target->title('Sleva '.$this->discount->label($taxed));
    }

    /** K vyslovení pro Báru: „10 %“, „500 Kč na položku „Obklad““. */
    public function spoken(): string
    {
        return $this->discount->spoken().$this->target->spoken();
    }
}
