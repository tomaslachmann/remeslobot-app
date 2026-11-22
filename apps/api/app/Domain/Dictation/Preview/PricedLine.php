<?php

namespace App\Domain\Dictation\Preview;

use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Documents\Totals\LineItem;

/**
 * Řádek náhledu částek s tím, odkud je jeho cena ({@see Totals}): položka výpočtu pro `DocumentTotals` a cena, se
 * kterou se počítá. Cena ceníku je `price_list`; řečená cena je `said` a platí jen pro tenhle doklad. U položky
 * z ceníku s jinou řečenou cenou nese řádek i cenu ceníku za jednotku, ať jde ukázat „380 Kč · ceník 350“
 * (rozhodnutí zakladatele 18. 11. 2026 v #1162: „Vzít 380 bez otázky a označit“).
 */
final readonly class PricedLine
{
    /**
     * @param  int  $amount  cena v haléřích, se kterou se řádek počítá
     * @param  string  $relation  vztah ceny k řádku: za jednotku, nebo za celý řádek
     * @param  int|null  $listUnitPrice  cena ceníku za jednotku u položky z ceníku počítané řečenou cenou
     */
    public function __construct(
        public LineItem $line,
        public PriceOrigin $origin,
        public int $amount,
        public string $relation,
        public ?int $listUnitPrice = null,
    ) {}

    /**
     * @return array{origin: string, amount: int, relation: string, list_unit_price?: int} `origin` je `price_list`, nebo `said`; `relation` je `per_unit`, nebo `per_line`
     */
    public function price(): array
    {
        return [
            'origin' => $this->origin->value,
            'amount' => $this->amount,
            'relation' => $this->relation,
            ...($this->listUnitPrice === null ? [] : ['list_unit_price' => $this->listUnitPrice]),
        ];
    }
}
