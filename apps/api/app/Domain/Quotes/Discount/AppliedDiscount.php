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
    /**
     * @param  array<string, int>|null  $shares  díly slevy podle kódu sazby v přijaté nabídce (`''` = bez sazby), když je mezi
     *                                           sazby už rozdělená ({@see self::splitByRate()}); jejich součet je hodnota slevy
     * @param  array<int, string>  $quoted  kód sazby, kterou měla v přijaté nabídce položka s klíčem řádku
     */
    public function __construct(public Discount $discount, public DiscountTarget $target, public ?array $shares = null, private array $quoted = []) {}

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

    /**
     * Rozděluje se fakturám po sazbách tak, jak ji mezi ně rozdělila přijatá nabídka? Pevná sleva z celé nabídky řečená bez
     * DPH: kdyby připadla na jinou sazbu než v nabídce, základ by seděl, ale DPH ne a zákazník by zaplatil jinou částku, než
     * přijal (zakladatel 31. 12. 2026: „Rozdělit podle sazeb“). Sleva s DPH tenhle problém nemá a sleva na položku jde s ní.
     */
    public function splitByRate(): bool
    {
        return $this->givenOnce() && $this->discount->meaning() === Discount::WITHOUT_VAT && $this->target->itemKey() === null;
    }

    /**
     * Kolik slevy je v které sazbě; sleva, která rozdělená není, je celá pod `''`.
     *
     * @return array<string, int>
     */
    public function amounts(): array
    {
        return $this->shares ?? ['' => $this->discount->value()];
    }

    /**
     * Táž sleva, ze které zbývá `$left` ve tvaru {@see self::amounts()}; `null`, když nic.
     *
     * @param  array<string, int>  $left
     * @param  array<int, string>  $quoted  sazby položek v přijaté nabídce podle klíče řádku
     */
    public function withAmounts(array $left, array $quoted = []): ?self
    {
        $left = array_filter($left, fn (int $amount): bool => $amount > 0);
        $reduced = $this->reducedTo(array_sum($left));

        return $reduced === null || ! $this->splitByRate() ? $reduced : new self($reduced->discount, $this->target, $left, $quoted);
    }

    /**
     * Do kterého dílu rozdělené slevy patří položka: podle sazby, kterou měla v přijaté nabídce, takže oprava sazby na faktuře
     * slevu nesebere. Položka, kterou klíč řádku s nabídkou nespojuje, patří podle své sazby.
     */
    public function shareOf(?int $key, ?string $vatCode): string
    {
        return $this->quoted[$key ?? 0] ?? $vatCode ?? '';
    }

    /**
     * Co ze slevy platí na doklad s položkami z dílů `$shares`; `null`, když na něm žádný není.
     *
     * @param  array<string|null>  $shares
     */
    public function within(array $shares): ?self
    {
        return $this->shares === null ? $this : $this->withAmounts(array_intersect_key($this->shares, array_flip(array_filter($shares, is_string(...)))));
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
