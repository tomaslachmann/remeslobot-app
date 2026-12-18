<?php

namespace App\Domain\Assistant\Script;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\SpokenAmount;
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
        return $this->item->unit_price <= 0 ? null : 'od '.$this->item->spokenUnitPrice().$this->taxNote();
    }

    /**
     * Orientační rozpětí (zakladatel 7. 11. 2026: „Dolů a +30 % (Recommended)“), meze z {@see bounds()}.
     * Text bez „za práci“ (zakladatel 7. 11. 2026: „Bez „za práci“ (Recommended)“) a bez slova „orientačně“:
     * že jde o odhad, řekne Bára sama a hlídá to kontrola tvrzení (zakladatel 19. 11. 2026, #1180: „Cena bez
     * slova, odhad hlídá kontrola“). Slovo ve frázi model kolem místa opakoval.
     */
    public function estimate(string $quantity): ?string
    {
        $bounds = $this->bounds($quantity);

        return $bounds === null ? null : $this->range(...$bounds).$this->taxNote();
    }

    /**
     * Meze téhož rozpětí jako {@see estimate()} jako částky („7 000 Kč“, „9 000 Kč“, u plátce i se základem ceny
     * jako sazba): opora tvrzení `price` je nese, aby kontrola tvrzení meze nepřepočítávala ze sazby a množství (#1180).
     *
     * @return array{from: string, to: string}|null
     */
    public function estimateBounds(string $quantity): ?array
    {
        $bounds = $this->bounds($quantity);

        return $bounds === null ? null : ['from' => SpokenAmount::of($bounds[0]).$this->taxNote(), 'to' => SpokenAmount::of($bounds[1]).$this->taxNote()];
    }

    /**
     * Meze v haléřích: dolní je částka zaokrouhlená dolů, horní částka + 30 %, také zaokrouhlená dolů,
     * krok podle řádu částky. Když by obě meze vyšly stejně (3 m² po 350 Kč), krok se zjemní, aby to
     * rozpětí zůstalo (moje volba). `null` = z množství částka nevyjde.
     *
     * @return array{int, int}|null
     */
    private function bounds(string $quantity): ?array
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

        return [$lower, $upper];
    }

    private function range(int $lower, int $upper): string
    {
        if ($upper >= 5 * self::THOUSAND && $lower % self::THOUSAND === 0 && $upper % self::THOUSAND === 0) {
            return intdiv($lower, self::THOUSAND).'–'.intdiv($upper, self::THOUSAND).' tisíc';
        }

        return SpokenAmount::number($lower).'–'.SpokenAmount::of($upper);
    }

    /**
     * U plátce základ ceny slovy z {@see PriceBasis::spoken()} („bez DPH“, „s DPH“), aby zákazník poznal, jestli je
     * cena konečná (živá zkouška #2113); neplátce DPH nezmiňuje, základ je pak `null`.
     */
    private function taxNote(): string
    {
        return $this->priceBasis === null ? '' : ' '.$this->priceBasis->spoken();
    }
}
