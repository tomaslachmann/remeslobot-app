<?php

namespace App\Domain\Quotes\Discount\Kinds\Amount;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\RecapRow;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Discount\Discount;

/**
 * Sleva v korunách („dej mu pětistovku dolů“, #2444), v haléřích. O tolik klesne částka, kterou zákazník zaplatí, tedy
 * u plátce včetně DPH (zakladatel 27. 12. 2026: „Z ceny s DPH (Recommended)“); s `$beforeVat` klesne o tolik základ
 * daně a DPH se dopočítá z něj, jen když to řemeslník výslovně řekl.
 *
 * Uložená hodnota na kartě a v žádosti zákazníka je vždy z částky k zaplacení: tu zákazník v nabídce vidí.
 */
final readonly class AmountDiscount implements Discount
{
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

    public function price(int $entered, RecapRow $row): int
    {
        return $this->beforeVat ? $row->base : $row->total;
    }

    public function reduction(int $price, string $spoken): int
    {
        if ($this->amount > $price) {
            throw new Rejection(self::OVER_PRICE, sprintf('Sleva %s je větší než cena %s, ze které se odečítá.', $spoken, SpokenAmount::of($price, 'CZK')));
        }

        return $this->amount;
    }

    public function meanings(): array
    {
        return [self::WITH_VAT => new self($this->amount), self::WITHOUT_VAT => new self($this->amount, beforeVat: true)];
    }

    public function fixed(): bool
    {
        return true;
    }

    public function reducedTo(int $left): ?self
    {
        return $left < 1 ? null : new self($left, $this->beforeVat);
    }

    public function meaning(): string
    {
        return $this->beforeVat ? self::WITHOUT_VAT : self::WITH_VAT;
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

    public function label(bool $taxed): string
    {
        return $this->spoken().($taxed && ! $this->beforeVat ? ' s DPH' : '');
    }
}
