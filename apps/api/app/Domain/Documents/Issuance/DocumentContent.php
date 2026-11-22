<?php

namespace App\Domain\Documents\Issuance;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Preview\Totals;
use App\Domain\Dictation\Preview\TotalsPreview;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\Check\PriceListCheck;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Units\Unit;
use App\Support\Time\LocalDate;

/**
 * Obsah, se kterým se doklad vystaví ({@see Issuance}): položky v pořadí, součty z `DocumentTotals`, základ ceny
 * a den plnění. Z hotového bloku diktátu ho skládá {@see self::fromDictation()} a peníze přitom nepočítá:
 * položky i součty převezme z náhledu částek ({@see Totals}), takže řemeslník schvaluje částku, kterou viděl
 * (#1162, #99).
 *
 * @phpstan-type ContentLine array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null, vat_mode: string, vat_rate_bp: int, origin: string, price_list_item_id: string|null}
 */
final readonly class DocumentContent
{
    /** Nejdelší název položky; stejnou mez hlídá CHECK `document_lines_name_check`. */
    public const int NAME_LIMIT = 500;

    /**
     * @param  non-empty-list<ContentLine>  $lines  položky ve tvaru sloupců `document_lines`
     * @param  ComputedTotals  $totals  součty týchž položek ve stejném pořadí
     * @param  string  $priceBasis  jméno modulu z `PriceBases`
     */
    public function __construct(public array $lines, public ComputedTotals $totals, public string $priceBasis, public LocalDate $taxableDate) {}

    /**
     * Obsah z hotového bloku diktátu `$dictationId` ve firmě z kontextu, uvnitř transakce vystavení.
     *
     * Nejdřív porovná ceny ceníku, které řemeslník viděl (`$previewed`), s ceníkem a jeho položky zamkne
     * ({@see PriceListCheck}). Pak spočítá náhled stejně jako diktát a odmítne, když se od schváleného liší:
     * jiné řádky počítané ceníkem (`preview_changed`) nebo jiná částka k úhradě (`total_changed`). Den plnění je
     * dnešek firmy jako v náhledu.
     *
     * Položka z ceníku nese svou položku ceníku i s řečenou cenou (`origin: said`, #1224). Cena za celý řádek je
     * na dokladu jedna položka v jednotce `lump_sum` s množstvím 1, tedy přesně to, co spočítal náhled.
     *
     * @param  array<string, PreviewedPrice>  $previewed  podle `row_id`: `TotalsPreview::$listPrices` náhledu, který řemeslník schválil
     * @param  int  $payable  částka k úhradě z téhož náhledu v haléřích
     *
     * @throws Rejection `price_list_changed`, `stale_price_list_item` ({@see PriceListCheck}); `dictation_not_ready`,
     *                   `document_not_computable`, `document_incomplete`, `preview_changed`, `total_changed`,
     *                   `invalid_document_line`
     */
    public static function fromDictation(string $dictationId, array $previewed, int $payable): self
    {
        $dictation = AggregateLookup::shared(Dictation::class, $dictationId);
        if (! $dictation->finished() || ($dictation->questions ?? []) !== []) {
            throw new Rejection('dictation_not_ready', 'Diktát ještě neskončil nebo čeká na odpověď.');
        }
        PriceListCheck::assertCurrent(array_values($previewed));
        $company = Company::current();
        $taxableDate = $company->today();
        $block = $dictation->block();
        $preview = app(Totals::class)->current($block) ?? throw new Rejection('document_not_computable', 'Z tohohle diktátu doklad spočítat nejde.');

        if (! $preview->complete() || $preview->rows === []) {
            throw new Rejection('document_incomplete', 'Doklad nejde vystavit, dokud nejde spočítat každý řádek.', ['unknown_rows' => $preview->unknownRows]);
        }
        if (self::prices($preview->listPrices) !== self::prices($previewed) || (string) $company->today() !== (string) $taxableDate) {
            throw new Rejection('preview_changed', 'Náhled dokladu se mezitím změnil. Podívej se na něj znovu.');
        }
        if ($preview->totals->payable !== $payable) {
            throw new Rejection('total_changed', 'Částka k úhradě se od náhledu změnila. Podívej se na něj znovu.', ['payable' => $preview->totals->payable]);
        }

        return new self(self::lines($block, $preview), $preview->totals, $preview->priceBasis, $taxableDate);
    }

    /**
     * @param  array<string, PreviewedPrice>  $prices
     * @return array<string, array{string, int}>
     */
    private static function prices(array $prices): array
    {
        ksort($prices);

        return array_map(fn (PreviewedPrice $price) => [strtolower($price->itemId), $price->unitPrice], $prices);
    }

    /**
     * @return non-empty-list<ContentLine>
     *
     * @throws Rejection
     */
    private static function lines(Block $block, TotalsPreview $preview): array
    {
        $values = app(ValueKinds::class);
        $lines = [];

        foreach ($preview->rows as $index => $rowId) {
            $item = $block->slot(RowSlot::key($rowId, 'item'))->value;
            $reference = $item === null ? null : $values->reference($item);
            $listed = $reference?->pool === ItemValue::NAME ? PriceListItem::query()->find($reference->id) : null;
            $name = $listed !== null ? $listed->name : ($item === null ? null : $values->rowName($item));
            $unit = $preview->prices[$index]['relation'] === PriceValue::PER_LINE
                ? Unit::LumpSum
                : ($listed !== null ? $listed->unit : self::saidUnit($block, $rowId));

            if ($name === null || mb_strlen($name) > self::NAME_LIMIT || $unit === null) {
                throw new Rejection('invalid_document_line', 'Položka dokladu potřebuje název do 500 znaků a jednotku.', ['row_id' => $rowId]);
            }
            $line = $preview->lineItems[$index];
            $lines[] = [
                'name' => $name,
                'quantity' => $line->quantity,
                'unit' => $unit->value,
                'unit_price' => $line->unitPrice,
                'vat_code' => $line->vatCode,
                'vat_mode' => $line->vatMode,
                'vat_rate_bp' => $preview->totals->lines[$index]['vat_rate_bp'],
                'origin' => $preview->prices[$index]['origin'],
                'price_list_item_id' => $listed?->id,
            ];
        }

        return $lines === [] ? throw new Rejection('document_incomplete', 'Doklad potřebuje položky.') : $lines;
    }

    /** Jednotka, kterou řemeslník řekl u volné položky; `null`, když ji neřekl. */
    private static function saidUnit(Block $block, string $rowId): ?Unit
    {
        $unit = $block->slot(RowSlot::key($rowId, 'unit'))->value?->data['value'] ?? null;

        return is_string($unit) ? Unit::tryFrom($unit) : null;
    }
}
