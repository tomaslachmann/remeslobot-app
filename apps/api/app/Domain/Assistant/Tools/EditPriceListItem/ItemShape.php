<?php

namespace App\Domain\Assistant\Tools\EditPriceListItem;

use App\Domain\Company\Company;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\PriceList\PriceListItem;

/**
 * Celá nová podoba položky ceníku z volání `edit_price_list_item` (#525): řečené hodnoty, jinak ty, co položka má.
 * Sazba řečená, jinak sazba položky, když sedí k plátcovství firmy, jinak výchozí sazba firmy (rozhodnutí implementace
 * #525). Nese i to, co Bára řekla, aby nástroj při návratu na stávající podobu stáhl jen karty toho, co se vrací
 * (review #2108 S5), a u samotné ceny nechal sazbu položky (S4).
 */
final readonly class ItemShape
{
    private function __construct(
        public string $name,
        public string $unit,
        public int $unitPrice,
        public ?string $vatCode,
        public bool $saidPrice,
        public bool $saidVat,
        public bool $saidOther,
        public bool $vatFits,
    ) {}

    /**
     * Podoba položky `$item` z vstupu volání `$said` a ceny `$price` v haléřích. Volá se ve firmě tahu.
     *
     * @param  array<string, mixed>  $said
     */
    public static function of(PriceListItem $item, array $said, ?int $price): self
    {
        $payer = Company::current()->vat_payer;
        $name = is_string($said['name'] ?? null) ? trim($said['name']) : null;
        $unit = is_string($said['unit'] ?? null) ? $said['unit'] : null;
        $vat = is_string($said['vat_code'] ?? null) ? $said['vat_code'] : null;
        $fits = $item->fitsVatPayer($payer);

        return new self(
            $name ?? $item->name,
            $unit ?? $item->unit->value,
            $price ?? $item->unit_price,
            $vat ?? ($fits ? $item->vat_code : DefaultVatCode::for($payer)),
            $price !== null,
            $vat !== null,
            $name !== null || $unit !== null || $vat !== null,
            $fits,
        );
    }
}
