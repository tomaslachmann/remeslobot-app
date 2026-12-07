<?php

namespace App\Domain\Documents\Drafts;

use App\Domain\Actions\Rejection;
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
    /** Pole položky, jejichž změnu nese událost úpravy konceptu ({@see self::changedFields()}). */
    public const array FIELDS = ['name', 'quantity', 'unit', 'unit_price', 'vat_code', 'origin', 'price_list_item_id', 'vat_estimated'];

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
     * Položka výpočtu v režimu DPH firmy ({@see CompanyPrices::line()}). Ověří tvar a meze stejně jako nabídka, ceník
     * a náhled: název a původ ({@see QuoteLine::describes()}), cena v mezích ceny ceníku ({@see PriceListItem::isPrice()}),
     * kladné množství a sazbu, kterou firma ke dni plnění `$prices->taxableDate` smí použít
     * ({@see PriceListItem::assertVatCode()}). Položku ceníku ověří až {@see DraftLines}, všechny jedním dotazem.
     *
     * @throws Rejection `invalid_document_line`, `invalid_price`, `invalid_quantity`, `vat_code_required`,
     *                   `vat_code_not_applicable`, `vat_rate_not_found`
     */
    public function forTotals(CompanyPrices $prices): LineItem
    {
        if (! QuoteLine::describes($this->name, $this->origin)) {
            throw new Rejection('invalid_document_line', 'Položka potřebuje název do 500 znaků a známý původ.');
        }
        if ($this->priceListItemId !== null && (! in_array($this->origin, QuoteLine::LISTED_ORIGINS, true) || ! Str::isUuid($this->priceListItemId))) {
            throw new Rejection('invalid_document_line', 'Položku ceníku jde uvést jen u položky z ceníku nebo s řečenou cenou.');
        }
        if ($this->vatEstimated && $this->vatCode === null) {
            throw new Rejection('invalid_document_line', 'Odhadnout jde jen sazbu, kterou položka má.');
        }
        if (! PriceListItem::isPrice($this->unitPrice)) {
            throw new Rejection('invalid_price', 'Cena položky musí být kladná a v rozumné výši.');
        }
        PriceListItem::assertVatCode($this->vatCode, $prices->taxableDate);
        $line = $prices->line($this->quantity, $this->unitPrice, $this->vatCode);
        /** @var numeric-string $quantity tvar ověřila položka výpočtu */
        $quantity = $this->quantity;

        if ($line === null || bccomp($quantity, '0', 3) <= 0) {
            throw new Rejection('invalid_quantity', 'Množství musí být kladné číslo s nejvýše třemi desetinnými místy.');
        }

        return $line;
    }

    /**
     * Kódy polí, ve kterých se položka liší od `$before` (stejné pořadí na dokladu), bez hodnot. Množství se porovná
     * jako číslo („20“ a „20.000“ je totéž), ID položky ceníku bez ohledu na velikost písmen.
     *
     * @return list<string> hodnoty z {@see self::FIELDS}
     */
    public function changedFields(self $before): array
    {
        /** @var numeric-string $quantity tvar ověřila položka výpočtu */
        $quantity = $this->quantity;
        /** @var numeric-string $previous tvar drží sloupec `numeric(12,3)` */
        $previous = $before->quantity;
        $same = [
            'name' => $this->name === $before->name,
            'quantity' => bccomp($quantity, $previous, 3) === 0,
            'unit' => $this->unit === $before->unit,
            'unit_price' => $this->unitPrice === $before->unitPrice,
            'vat_code' => $this->vatCode === $before->vatCode,
            'origin' => $this->origin === $before->origin,
            'price_list_item_id' => strtolower($this->priceListItemId ?? '') === strtolower($before->priceListItemId ?? ''),
            'vat_estimated' => $this->vatEstimated === $before->vatEstimated,
        ];

        return array_keys(array_filter($same, fn (bool $equal) => ! $equal));
    }

    /**
     * Táž položka jako položka nabídky (#1528): s režimem DPH z položky výpočtu `$line` ({@see forTotals()}) a i s odhadem
     * sazby. Položka nabídky se tak sestaví a ocení stejně jako položka konceptu faktury; sazbu v procentech dopočítá
     * zápis verze z `DocumentTotals`.
     */
    public function quoteLine(LineItem $line): QuoteLine
    {
        return new QuoteLine($this->name, $line->quantity, $this->unit, $this->unitPrice, $line->vatMode, $this->vatCode, $this->origin, $this->priceListItemId, $this->vatEstimated);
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
