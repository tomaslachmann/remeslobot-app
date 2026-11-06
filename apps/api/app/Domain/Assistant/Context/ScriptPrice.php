<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\PriceList\PriceListItem;
use InvalidArgumentException;

/** Potvrzená sazba. Množství je strukturovaný vstup v jednotce položky. */
final readonly class ScriptPrice
{
    public function __construct(private PriceListItem $item, private ?string $priceBasis) {}

    /** @return array{id: string, name: string, unit: string, unit_price_hellers: int, price_basis: string|null, rate: string} */
    public function data(): array
    {
        return [
            'id' => $this->item->id,
            'name' => $this->item->name,
            'unit' => $this->item->unit->value,
            'unit_price_hellers' => $this->item->unit_price,
            'price_basis' => $this->priceBasis,
            'rate' => 'od '.$this->money($this->item->unit_price).'/'.$this->item->unit->label().$this->taxNote(),
        ];
    }

    /**
     * Rozpětí okolo vypočtené částky za vybranou položku; jen prezentace, žádný příplatek.
     * U 4 200 Kč je to 4–5 tisíc podle vize. Na hranici násobku zůstává jedna částka.
     */
    public function estimate(string $quantity): ?string
    {
        try {
            $amount = (new LineItem($quantity, $this->item->unit_price, 'non_payer'))->amount();
        } catch (InvalidArgumentException|Rejection) {
            return null;
        }
        /** @var numeric-string $quantity tvar ověřil konstruktor LineItem */
        if (bccomp($quantity, '0', 3) <= 0) {
            return null;
        }

        $step = $amount >= 100000 ? 100000 : ($amount >= 10000 ? 10000 : 100);
        $remainder = $amount % $step;
        $lower = $amount - $remainder;
        $increment = $remainder === 0 ? 0 : $step - $remainder;
        $upper = $amount <= PHP_INT_MAX - $increment ? $amount + $increment : $amount;
        $range = $lower === $upper ? $this->money($lower) : $this->number($lower).'–'.$this->money($upper);

        return 'orientačně '.$range.$this->taxNote().' za tuto položku';
    }

    private function taxNote(): string
    {
        return $this->priceBasis === 'net' ? ' bez DPH' : '';
    }

    private function money(int $amount): string
    {
        return $this->number($amount).' Kč';
    }

    private function number(int $amount): string
    {
        $crowns = preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', (string) intdiv($amount, 100));
        $hellers = $amount % 100;

        return $crowns.($hellers === 0 ? '' : sprintf(',%02d', $hellers));
    }
}
