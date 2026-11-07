<?php

namespace App\Domain\Assistant\Script;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\PriceList\PriceListItem;
use InvalidArgumentException;

/** Potvrzená sazba. Množství je strukturovaný vstup v jednotce položky. */
final readonly class ScriptPrice
{
    /** Tisíc korun v haléřích: od pěti tisíc se rozpětí říká „7–9 tisíc“ (`vize-v4.md`). */
    private const int THOUSAND = 100000;

    public string $id;

    public function __construct(private PriceListItem $item, private ?PriceBasis $priceBasis)
    {
        $this->id = $item->id;
    }

    /** @return array{id: string, name: string, unit: string, rate?: string} */
    public function data(): array
    {
        $rate = $this->rate();

        return [
            'id' => $this->id,
            'name' => $this->item->name,
            'unit' => $this->item->unit->value,
            ...($rate === null ? [] : ['rate' => $rate]),
        ];
    }

    /** Sazba „od“; položka za 0 Kč žádnou nemá. */
    public function rate(): ?string
    {
        return $this->item->unit_price <= 0 ? null : 'od '.$this->money($this->item->unit_price).'/'.$this->item->unit->label().$this->taxNote();
    }

    /**
     * Orientační rozpětí (zakladatel 7. 11. 2026: „Dolů a +30 % (Recommended)“): dolní mez je částka
     * zaokrouhlená dolů, horní částka + 30 %, také zaokrouhlená dolů, krok podle řádu částky.
     * Když by obě meze vyšly stejně (3 m² po 350 Kč), krok se zjemní, aby to rozpětí zůstalo
     * (moje volba). Text bez „za práci“ (zakladatel 7. 11. 2026: „Bez „za práci“ (Recommended)“).
     */
    public function estimate(string $quantity): ?string
    {
        try {
            $amount = (new LineItem($quantity, $this->item->unit_price, 'non_payer'))->amount();
        } catch (InvalidArgumentException|Rejection) {
            return null;
        }
        if ($amount <= 0 || $amount > intdiv(PHP_INT_MAX, 3)) {
            return null;
        }
        $top = $amount + intdiv($amount * 3, 10);
        $step = $amount >= self::THOUSAND ? self::THOUSAND : ($amount >= 10000 ? 10000 : 100);
        do {
            $lower = $amount - $amount % $step;
            $upper = $top - $top % $step;
            $step = intdiv($step, 10);
        } while (($lower === $upper || $lower === 0) && $step > 0);

        return 'orientačně '.$this->range($lower, $upper).$this->taxNote();
    }

    private function range(int $lower, int $upper): string
    {
        if ($upper >= 5 * self::THOUSAND && $lower % self::THOUSAND === 0 && $upper % self::THOUSAND === 0) {
            return intdiv($lower, self::THOUSAND).'–'.intdiv($upper, self::THOUSAND).' tisíc';
        }

        return $this->number($lower).'–'.$this->money($upper);
    }

    private function taxNote(): string
    {
        return $this->priceBasis?->excludesVat() === true ? ' bez DPH' : '';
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
