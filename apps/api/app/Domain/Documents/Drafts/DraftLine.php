<?php

namespace App\Domain\Documents\Drafts;

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use Illuminate\Support\Str;

/**
 * Položka konceptu faktury (CONTEXT: Koncept, Položka; #1487): co řemeslník nebo Bára na položce mění (název, množství,
 * jednotka, cena za jednotku v haléřích, sazba DPH) a odkud je. Režim DPH ani sazbu v procentech nenese: režim je podle
 * plátcovství firmy a sazbu ke dni plnění spočítá `DocumentTotals`. Původ je metadata bez odlišného chování.
 *
 * Sazba je odhad (`$vatEstimated`), když ji nikdo neřekl a položka má výchozí sazbu firmy (CONTEXT: Výchozí sazba DPH).
 * Koncept ji uloží i s příznakem, vystavení ji nepřevezme ({@see DocumentContent::fromDraft()}).
 *
 * @phpstan-import-type ContentLine from DocumentContent
 *
 * @phpstan-type StoredLine array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null, origin: string, price_list_item_id: string|null, vat_estimated: bool}
 */
final readonly class DraftLine
{
    /** Původy, u kterých smí být položka ceníku; totéž hlídá CHECK `document_lines_price_list_item_check`. */
    private const array LISTED_ORIGINS = [PriceOrigin::PriceList->value, PriceOrigin::Said->value];

    /**
     * @param  string  $quantity  desetinný řetězec ve tvaru sloupce `numeric(12,3)`, kladný
     * @param  int  $unitPrice  cena za jednotku v haléřích v základu ceny firmy
     * @param  string|null  $vatCode  kód sazby z `vat_rates`; plátce ho má vždy, neplátce nikdy
     * @param  string  $origin  odkud položka je, hodnota z `QuoteLine::ORIGINS` (stejné hlídá CHECK `document_lines_origin_check`)
     * @param  bool  $vatEstimated  sazba `$vatCode` je jen odhad výchozí sazbou firmy
     */
    public function __construct(
        public string $name,
        public string $quantity,
        public Unit $unit,
        public int $unitPrice,
        public ?string $vatCode,
        public string $origin,
        public ?string $priceListItemId = null,
        public bool $vatEstimated = false,
    ) {}

    /**
     * Položka z řádku `document_lines` konceptu ({@see DraftLines::of()}).
     *
     * @param  StoredLine  $row
     */
    public static function fromRow(array $row): self
    {
        return new self($row['name'], $row['quantity'], Unit::from($row['unit']), $row['unit_price'], $row['vat_code'], $row['origin'], $row['price_list_item_id'], $row['vat_estimated']);
    }

    /**
     * Položka výpočtu v režimu DPH firmy ({@see CompanyPrices::line()}). Ověří tvar a meze stejně jako ceník a náhled:
     * název do {@see DocumentContent::NAME_LIMIT} znaků, známý původ, cena v mezích ceny ceníku
     * ({@see PriceListItem::isPrice()}), kladné množství a sazbu, kterou firma ke dnešku smí použít
     * ({@see PriceListItem::assertVatCode()}). Položku ceníku ověří až {@see DraftLines}, všechny jedním dotazem.
     *
     * @throws Rejection `invalid_document_line`, `invalid_price`, `invalid_quantity`, `vat_code_required`,
     *                   `vat_code_not_applicable`, `vat_rate_not_found`
     */
    public function forTotals(CompanyPrices $prices): LineItem
    {
        if (trim($this->name) === '' || mb_strlen($this->name) > DocumentContent::NAME_LIMIT || ! in_array($this->origin, QuoteLine::ORIGINS, true)) {
            throw new Rejection('invalid_document_line', 'Položka potřebuje název do 500 znaků a známý původ.');
        }
        if ($this->priceListItemId !== null && (! in_array($this->origin, self::LISTED_ORIGINS, true) || ! Str::isUuid($this->priceListItemId))) {
            throw new Rejection('invalid_document_line', 'Položku ceníku jde uvést jen u položky z ceníku nebo s řečenou cenou.');
        }
        if ($this->vatEstimated && $this->vatCode === null) {
            throw new Rejection('invalid_document_line', 'Odhadnout jde jen sazbu, kterou položka má.');
        }
        if (! PriceListItem::isPrice($this->unitPrice)) {
            throw new Rejection('invalid_price', 'Cena položky musí být kladná a v rozumné výši.');
        }
        PriceListItem::assertVatCode($this->vatCode);
        $line = $prices->line($this->quantity, $this->unitPrice, $this->vatCode);
        /** @var numeric-string $quantity tvar ověřila položka výpočtu */
        $quantity = $this->quantity;

        if ($line === null || bccomp($quantity, '0', 3) <= 0) {
            throw new Rejection('invalid_quantity', 'Množství musí být kladné číslo s nejvýše třemi desetinnými místy.');
        }

        return $line;
    }

    /**
     * Položka ve tvaru sloupců `document_lines`, jak ji převezme vystavení: s režimem z položky výpočtu `$line`
     * a sazbou z `DocumentTotals`.
     *
     * @return ContentLine
     */
    public function content(LineItem $line, int $vatRateBp): array
    {
        return [
            'name' => $this->name,
            'quantity' => $line->quantity,
            'unit' => $this->unit->value,
            'unit_price' => $this->unitPrice,
            'vat_code' => $this->vatCode,
            'vat_mode' => $line->vatMode,
            'vat_rate_bp' => $vatRateBp,
            'origin' => $this->origin,
            'price_list_item_id' => $this->priceListItemId,
        ];
    }
}
