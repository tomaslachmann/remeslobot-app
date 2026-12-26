<?php

namespace App\Domain\Quotes\Discount\Kinds\Amount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Discount\Discount;

/**
 * Sleva v korunách („dej mu pětistovku dolů“, #2444), v haléřích. O tolik klesne částka, kterou zákazník zaplatí, tedy
 * u plátce včetně DPH; s `$beforeVat` klesne o tolik základ daně a DPH se dopočítá z něj. Ceny všech položek klesnou ve
 * stejném poměru jako u procent (zakladatel 17. 12. 2026: „Snížit ceny položek (Doporučeno)“).
 *
 * Uložená hodnota (volba na kartě, žádost zákazníka) je vždy z částky k zaplacení: tu zákazník v nabídce vidí.
 */
final readonly class AmountDiscount implements Discount
{
    /** Sleva je větší než cena, ze které se odečítá. */
    public const string OVER_PRICE = 'discount_over_price';

    /** @param  int  $amount  haléře, aspoň 1 */
    public function __construct(private int $amount, private bool $beforeVat = false) {}

    public static function field(): string
    {
        return 'discount_amount';
    }

    public static function from(int $value): ?self
    {
        return $value < 1 ? null : new self($value);
    }

    public function value(): int
    {
        return $this->amount;
    }

    public function share(ComputedTotals $whole): array
    {
        $price = $this->price($whole);
        if ($this->amount > $price) {
            throw new Rejection(self::OVER_PRICE, sprintf('Sleva %s je větší než cena nabídky %s.', $this->spoken(), SpokenAmount::of($price, 'CZK')));
        }

        return [$price - $this->amount, $price];
    }

    public function missing(ComputedTotals $whole, ComputedTotals $after): int
    {
        return $this->price($whole) - $this->amount - $this->price($after);
    }

    public function reached(ComputedTotals $whole, ComputedTotals $after): ?self
    {
        $amount = $this->price($whole) - $this->price($after);

        return $amount < 1 ? null : new self($amount, $this->beforeVat);
    }

    public function half(): ?self
    {
        $half = intdiv($this->amount, 2);

        return $half === 0 ? null : new self($half, $this->beforeVat);
    }

    public function spoken(): string
    {
        return SpokenAmount::of($this->amount, 'CZK').($this->beforeVat ? ' bez DPH' : '');
    }

    /** Částka, ze které se sleva odečítá. */
    private function price(ComputedTotals $totals): int
    {
        return $this->beforeVat ? $totals->base : $totals->payable;
    }
}
