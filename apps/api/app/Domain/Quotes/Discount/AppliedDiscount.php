<?php

namespace App\Domain\Quotes\Discount;

use App\Domain\Quotes\Content\QuoteLine;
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

    /**
     * Dá se jen jednou, i když se nabídka nebo její položka fakturuje po částech (pevná částka; zakladatel 31. 12. 2026:
     * „Celá na první faktuře“, i u slevy na položku)? Procenta se počítají na každou fakturu.
     */
    public function givenOnce(): bool
    {
        return $this->discount->fixed();
    }

    /** Táž sleva na totéž, ze které zbývá `$left` ({@see Discount::reducedTo()}); `null`, když nic. */
    public function reducedTo(int $left): ?self
    {
        $discount = $this->discount->reducedTo($left);

        return $discount === null ? null : new self($discount, $this->target);
    }

    /** @return array<string, int|string> tvar k uložení */
    public function data(): array
    {
        return [...Discounts::data($this->discount), 'vat' => $this->discount->meaning(), ...Targets::data($this->target)];
    }

    /**
     * Název řádku slevy mezi položkami `$items`; `$taxed` = nabídka má DPH. `$rate` je sazba řádku, když sleva stojí ve
     * víc sazbách a řádky by se jinak jmenovaly stejně: „Sleva 500 Kč s DPH (21 %)“.
     *
     * @param  list<QuoteLine>  $items
     */
    public function title(bool $taxed, array $items = [], ?string $rate = null): string
    {
        return $this->target->title('Sleva '.$this->discount->label($taxed).($rate === null ? '' : " ({$rate})"), $items);
    }

    /**
     * K vyslovení pro Báru: „10 %“, „500 Kč na položku „Obklad““ (název položky v `$items`).
     *
     * @param  list<QuoteLine>  $items
     */
    public function spoken(array $items): string
    {
        return $this->discount->spoken().$this->target->spoken($items);
    }
}
