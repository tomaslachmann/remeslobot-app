<?php

namespace App\Domain\Dictation\Preview;

use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\PriceListItem;

/**
 * Řádek náhledu částek s tím, odkud je jeho cena ({@see Totals}): položka výpočtu pro `DocumentTotals` a cena, se
 * kterou se počítá. Cena ceníku je `price_list`; řečená cena je `said` a platí jen pro tenhle doklad. U položky
 * z ceníku s jinou řečenou cenou nese řádek i cenu ceníku za jednotku, ať jde ukázat „380 Kč · ceník 350“
 * (rozhodnutí zakladatele 18. 11. 2026 v #1162: „Vzít 380 bez otázky a označit“).
 *
 * Nese i to, z čeho řádek vznikl (položka ceníku, řečený název a jednotka): vystavení dokladu to převezme a blok
 * už znovu nečte (#48).
 */
final readonly class PricedLine
{
    /**
     * @param  string  $relation  vztah ceny k řádku: za jednotku, nebo za celý řádek
     * @param  int|null  $listUnitPrice  cena ceníku za jednotku u položky z ceníku počítané řečenou cenou
     * @param  PreviewedPrice|null  $listPrice  položka ceníku a její cena u řádku bez řečené ceny, počítaného cenou ceníku (#99)
     * @param  PriceListItem|null  $item  položka ceníku řádku, i když se počítá řečenou cenou; `null` u volné položky
     * @param  string|null  $saidName  jak řemeslník řekl volnou položku
     * @param  string|null  $saidUnit  jednotka, kterou řemeslník u řádku řekl (hodnota `Unit`)
     * @param  bool  $vatEstimated  sazba je odhad (výchozí sazba firmy u volné položky plátce), ne z ceníku ani řečená;
     *                              náhled s ní počítá, vystavení dokladu ji nepřevezme
     */
    public function __construct(
        public LineItem $line,
        public PriceOrigin $origin,
        public string $relation,
        public ?int $listUnitPrice = null,
        public ?PreviewedPrice $listPrice = null,
        public ?PriceListItem $item = null,
        public ?string $saidName = null,
        public ?string $saidUnit = null,
        public bool $vatEstimated = false,
    ) {}

    /**
     * @return array{origin: string, amount: int, relation: string, list_unit_price?: int} `origin` je `price_list`, nebo `said`; `relation` je `per_unit`, nebo `per_line`
     */
    public function price(): array
    {
        return [
            'origin' => $this->origin->value,
            // Cena, se kterou se počítá, je jen jedna: ta v položce výpočtu.
            'amount' => $this->line->unitPrice,
            'relation' => $this->relation,
            ...($this->listUnitPrice === null ? [] : ['list_unit_price' => $this->listUnitPrice]),
        ];
    }
}
