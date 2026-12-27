<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Costs\Receipts\Lines\ReceiptLinesReading;
use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Drawer\Records\Costs\CostsRecordKind;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Units\Money\MoneyInput;
use App\Domain\Units\Unit;
use Closure;
use Illuminate\Support\Str;

/**
 * Položky faktury z volání `propose_invoice` (#1506) a nabídky z `draft_quote` (#1529) jako položky konceptu ({@see DraftLine}). Model posílá jen
 * strukturovaná data, jak je řemeslník řekl (ADR 0041); kód nic nevykládá a nic nepočítá, jen doplní z ceníku a profilu
 * firmy, co řečeno nebylo, a cenu řečenou s DPH (`unit_price_with_vat`) převede na cenu firmy ({@see CompanyPrices::fromVatInclusive()}). Pravidla převodu platí jako u diktátu faktury (`InvoiceSentence`):
 * - položka ceníku (jen potvrzená, {@see CompanyPrices}) nese svou položku; bez řečené ceny, nebo s řečenou cenou ve
 *   výši ceníku, má cenu ceníku (`price_list`), jinak řečenou cenu (`said`); jiná řečená jednotka je jiná položka;
 * - řádek, který už v konceptu je a jeho položka ceníku mezitím platit přestala (vyřazená, #525), drží svou cenu,
 *   jednotku, sazbu i původ ({@see KeptDraftLines}); řečená jiná cena je `said`. Když nejde určit, který řádek konceptu to
 *   je, a cena, jednotka nebo sazba na tom závisí, zeptá se na ni. Nový odkaz na takovou položku se odmítne;
 * - volná položka potřebuje cenu za jednotku i jednotku: cena za jednotku bez jednotky se odmítne;
 * - sazba je řečená, jinak z ceníku; volná položka plátce bez řečené sazby dostane výchozí sazbu firmy jako odhad
 *   (`vat_estimated`), Bára se doptá (#1485) a vystavení takový koncept odmítne; neplátce sazbu nemá.
 * Tvar a meze položek (název, množství, cena, sazba) ověří {@see DraftLines::priced()} jako úprava konceptu, ještě než
 * se koncept založí. Zdroj přeúčtované položky (#1464) je náklad z volání a položka jeho účtenky podle čísla (#1465).
 * Volá se ve firmě tahu.
 */
final class SaidInvoiceLines
{
    /**
     * Doptání na sazbu položek s odhadem, jedno znění pro fakturu ({@see InvoiceCards::REMEDIES}) i nabídku
     * (`draft_quote`); zakladatel 25. 11. 2026: „Zeptat se na sazbu (Doporučeno)“ (#1485).
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string ASK_RATE = 'Řekni to řemeslníkovi a zeptej se ho, jestli je u těch položek základní, nebo snížená sazba (snížená bývá u práce na bydlení). Sazbu sama nevybírej.';

    /** Popis zdroje položky ve schématu faktury (#1464, #1465). TODO(#746): změna textu pro model bez evalu. */
    private const string SOURCE_COST = 'Jen když přidáváš novou položku z nákladu nebo z účtenky: cost_id nebo adresa nákladu (costs/…) z hledání nebo get_record. U položky, která v konceptu už je, null – její náklad zůstane sám. Jinak null.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string SOURCE_RECEIPT_ITEM = 'Jen s cost_id u nové položky z účtenky: číslo položky (item) z get_record nákladu nebo z read_receipt. Prodejní cenu vezmi z ceníku (price_list_item_id), jinak se řemeslníka zeptej, za kolik ji fakturovat; nákupní cena z účtenky prodejní cena není. Jinak null.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string RECEIPT_ITEM_WITHOUT_COST = 'Položka %d: číslo položky účtenky patří jen k položce s cost_id nákladu, ke kterému účtenka patří.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string RECEIPT_ITEM_NOT_NUMBER = 'Položka %d: číslo položky účtenky musí být celé číslo (item) z get_record nákladu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string UNKNOWN_RECEIPT_ITEM = 'Položka %d: účtenka toho nákladu položku číslo %d nemá. Vezmi číslo položky z get_record nákladu.';

    /**
     * Popis údaje „cena je s DPH“ u položky faktury (#1465, zakladatel 21. 12. 2026: „Spočítá kód“).
     * TODO(#746): změna textu pro model bez evalu.
     */
    private const string WITH_VAT = 'true, jen když řemeslník řekl, že unit_price je cena s DPH (třeba nákupka z účtenky s DPH): pošli unit_price, jak ji řekl, a cenu bez DPH spočítá nástroj podle sazby položky; sama ji nepočítej. U položky z výsledku propose_invoice false: unit_price tam už je cena faktury. Jinak false.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string WITH_VAT_RATE_REQUIRED = 'Položka %d: cenu s DPH přepočítá nástroj na cenu bez DPH až podle sazby, a tu řemeslník neřekl. '.self::ASK_RATE.' Až ji řekne, pošli položku znovu s vat_code a unit_price_with_vat true.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string LINES_REQUIRED = 'Pošli aspoň jednu položku.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string UNKNOWN_ITEM = 'Položka %d: v ceníku firmy ji nenajdu (jen potvrzené položky). Pošli ji bez price_list_item_id jako volnou položku s cenou a jednotkou, jak je řekl řemeslník.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string OTHER_UNIT = 'Položka %d: položka ceníku je v jednotce %s, ne v té, kterou jsi poslala. Jiná jednotka je jiná položka: pošli ji bez price_list_item_id, nebo v jednotce ceníku.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string UNIT_REQUIRED = 'Položka %d: u ceny za jednotku chybí jednotka. Zeptej se řemeslníka, za jakou jednotku cena je; cenu za celou práci pošli s jednotkou lump_sum a množstvím 1.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string PRICE_REQUIRED = 'Položka %d: chybí cena. Zeptej se řemeslníka, kolik za ni chce; sama ji nedomýšlej.';

    /**
     * Schéma jedné položky ve vstupu nástroje, který položky převádí touto třídou (faktura i nabídka, #1529). Faktura
     * (`$sourced`) má navíc zdroj přeúčtované položky (#1464) jen k přidání nové položky z nákladu; zdroj položky, která
     * v konceptu už je, drží server (`KeptSources`). Nabídka zdroj nemá; její nástroj přidá vlastní pole (`$extra`).
     *
     * @param  array<string, array<string, mixed>>  $extra  další, volitelná pole položky
     * @return array<string, mixed>
     */
    public static function schema(bool $sourced = false, array $extra = []): array
    {
        $nullable = fn (string $type, string $description) => ['type' => [$type, 'null'], 'description' => $description];
        $line = [
            'name' => ['type' => 'string', 'description' => 'Název položky, jak ho řekl řemeslník.'],
            'quantity' => ['type' => 'string', 'description' => 'Množství jako desetinné číslo v textu, s tečkou.'],
            'unit' => ['type' => ['string', 'null'], 'enum' => [...Unit::values(), null], 'description' => 'Jednotka; u položky z ceníku null, pokud řemeslník neřekl jinou.'],
            'unit_price' => MoneyInput::schema('Cena za jednotku, jak ji řekl řemeslník; u položky z ceníku bez řečené ceny null.', nullable: true),
            'price_list_item_id' => $nullable('string', 'ID nebo adresa položky ceníku (price_list/…) z výsledku hledání; jinak null.'),
            'vat_code' => ['type' => ['string', 'null'], 'enum' => ['standard', 'reduced', null], 'description' => 'Sazba DPH, jen když ji řemeslník řekl (standard = základní, reduced = snížená); jinak null.'],
        ];

        $required = array_keys($line);
        $line = [...$line, ...$extra];
        if ($sourced) {
            // Volitelné (nástroj faktury není strict): běžná položka zdroj ani cenu s DPH nemá. Vynechaný údaj je cena
            // bez DPH, tedy dnešní chování, a u nákupní ceny se Bára zeptá ({@see PurchasePricedLines}).
            $line['unit_price_with_vat'] = ['type' => ['boolean', 'null'], 'description' => self::WITH_VAT];
            $line['cost_id'] = $nullable('string', self::SOURCE_COST);
            $line['receipt_item'] = ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => self::SOURCE_RECEIPT_ITEM];
        }

        return ['type' => 'object', 'properties' => $line, 'required' => $required, 'additionalProperties' => false];
    }

    /**
     * Položky konceptu v pořadí volání.
     *
     * @param  list<DraftLine>  $draft  položky upravovaného konceptu před zápisem
     * @return non-empty-list<DraftLine>
     *
     * @throws Rejection `document_lines_required`, `invalid_unit`, `unknown_price_list_item`, `vat_code_required` a odmítnutí položky
     *                   ({@see DraftLines::priced()}), s pořadím položky v textu
     */
    public static function from(mixed $lines, array $draft = []): array
    {
        if (! is_array($lines) || $lines === []) {
            throw new Rejection('document_lines_required', self::LINES_REQUIRED);
        }
        $lines = array_values(array_map(fn (mixed $line): array => is_array($line) ? $line : [], $lines));
        // Jen ID ve tvaru UUID jdou do dotazu na ceník; jiná hodnota položku neurčí a je neznámá položka.
        $references = array_values(array_filter(array_map(self::reference(...), $lines), fn (?Reference $reference) => $reference !== null && Str::isUuid($reference->id)));
        $prices = CompanyPrices::current($references);
        $retired = self::retired($lines, $draft, $prices);
        $candidates = KeptDraftLines::candidates($draft, $retired);
        $drafted = [];
        foreach ($lines as $index => $line) {
            $kept = isset($retired[$index]) ? self::kept($retired[$index], $candidates[$index], $index + 1, $prices) : null;
            $drafted[] = self::line($line, $index + 1, $prices, $kept);
        }
        try {
            // Tvar a meze položek ověří tatáž kontrola jako úprava konceptu, ať neplatná položka koncept nezaloží.
            DraftLines::priced($drafted, $prices, $prices->taxableDate, PaymentMethod::Cashless);
        } catch (Rejection $rejection) {
            $line = $rejection->data['line'] ?? null;
            throw new Rejection($rejection->reasonCode, (is_int($line) ? "Položka {$line}: " : '').$rejection->getMessage(), $rejection->data);
        }

        return $drafted;
    }

    /**
     * Řádky volání s odkazem na položku, která v ceníku neplatí, k nalezení jejich řádků konceptu. Cena řečená s DPH se
     * přepočte sazbou řečenou, jinak společnou řádkům konceptu té položky; mají-li různou, bez sazby to nejde.
     *
     * @param  list<array<array-key, mixed>>  $lines
     * @param  list<DraftLine>  $draft
     * @return array<int, SaidRetiredLine>
     *
     * @throws Rejection
     */
    private static function retired(array $lines, array $draft, CompanyPrices $prices): array
    {
        $retired = [];
        foreach ($lines as $index => $line) {
            $reference = self::reference($line);
            if ($reference === null || $prices->item($reference) !== null) {
                continue;
            }
            $price = self::price($line['unit_price'] ?? null, $index + 1);
            $saidVat = self::saidVatCode($line, $prices);
            if ($price !== null && ($line['unit_price_with_vat'] ?? false) === true && $prices->addsVat()) {
                $stored = array_filter($draft, fn (DraftLine $old) => $old->priceListItemId === $reference->id);
                $rates = $saidVat !== null ? [$saidVat] : array_values(array_unique(array_column($stored, 'vatCode')));
                if (count($rates) > 1) {
                    throw new Rejection('vat_code_required', sprintf(self::WITH_VAT_RATE_REQUIRED, $index + 1));
                }
                $price = self::withoutVat($price, $rates[0] ?? null, $prices, $index + 1);
            }
            $retired[$index] = new SaidRetiredLine($reference->id, self::saidName($line), self::quantity($line['quantity'] ?? null), self::saidUnit($line), $price, $saidVat);
        }

        return $retired;
    }

    /**
     * @param  array<array-key, mixed>  $line
     * @param  ?DraftLine  $kept  řádek konceptu, ze kterého řádek s vyřazenou položkou přebírá ({@see self::kept()})
     *
     * @throws Rejection
     */
    private static function line(array $line, int $position, CompanyPrices $prices, ?DraftLine $kept): DraftLine
    {
        $reference = self::reference($line);
        $name = self::saidName($line);
        $quantity = self::quantity($line['quantity'] ?? null);
        $unit = self::saidUnit($line);
        $price = self::price($line['unit_price'] ?? null, $position);
        $saidVat = self::saidVatCode($line, $prices);
        $withVat = ($line['unit_price_with_vat'] ?? false) === true && $price !== null;
        // Zdroj (#1464): náklad z volání, položku účtenky podle čísla dosadí server (#1465); že náklad a položka sedí
        // k faktuře, ověří úprava konceptu (`DraftLineSources`).
        [$costId, $receiptLineId] = self::source($line, $position);
        if ($reference !== null) {
            [$listedUnit, $listedPrice, $listedVat, $itemId, $listedOrigin, $listedEstimated] = self::listed($reference, $position, $prices, $kept);
            if ($unit !== null && $unit !== $listedUnit) {
                throw new Rejection('invalid_unit', sprintf(self::OTHER_UNIT, $position, $listedUnit->value));
            }
            $price = $withVat ? self::withoutVat($price, $saidVat ?? $listedVat, $prices, $position) : $price;
            $origin = $price === null || $price === $listedPrice ? $listedOrigin : PriceOrigin::Said->value;

            return new DraftLine($name, $quantity, $listedUnit, $price ?? $listedPrice, $saidVat ?? $listedVat, $origin, $itemId, $saidVat === null && $listedEstimated, sourceCostId: $costId, sourceReceiptLineId: $receiptLineId);
        }
        if ($price === null) {
            throw new Rejection('invalid_document_line', sprintf(self::PRICE_REQUIRED, $position));
        }
        if ($unit === null) {
            throw new Rejection('invalid_unit', sprintf(self::UNIT_REQUIRED, $position));
        }
        // Odhadnutá sazba cenu bez DPH neurčí: přepočet by z odhadu udělal částku (#1485).
        if ($withVat && $saidVat === null && $prices->addsVat()) {
            throw new Rejection('vat_code_required', sprintf(self::WITH_VAT_RATE_REQUIRED, $position));
        }
        $price = $withVat ? self::withoutVat($price, $saidVat, $prices, $position) : $price;

        return new DraftLine($name, $quantity, $unit, $price, $saidVat ?? $prices->freeItemVatCode, PriceOrigin::Said->value, null, $saidVat === null && $prices->freeItemVatCode !== null, $costId, $receiptLineId);
    }

    /**
     * Řádek konceptu, ze kterého řádek s vyřazenou položkou převezme, co volání neřeklo. Liší-li se v tom kandidáti,
     * neuhádne se a Bára se zeptá na to, co chybí; co volání řeklo, se podruhé neptá.
     *
     * @param  list<DraftLine>  $candidates  {@see KeptDraftLines::candidates()}
     * @return ?DraftLine `null` u nového odkazu, který kandidáta nemá
     *
     * @throws Rejection `invalid_document_line` (cena), `invalid_unit`, `vat_code_required`
     */
    private static function kept(SaidRetiredLine $said, array $candidates, int $position, CompanyPrices $prices): ?DraftLine
    {
        $differ = fn (Closure $value) => count(array_unique(array_map(fn (DraftLine $line) => serialize($value($line)), $candidates))) > 1;
        if ($said->unitPrice === null && $differ(fn (DraftLine $line) => $line->unitPrice)) {
            throw new Rejection('invalid_document_line', sprintf(self::PRICE_REQUIRED, $position));
        }
        if ($said->unit === null && $differ(fn (DraftLine $line) => $line->unit)) {
            throw new Rejection('invalid_unit', sprintf(self::UNIT_REQUIRED, $position));
        }
        // Neplátce sazbu říct nemůže, tak se na ni neptá.
        if ($said->vatCode === null && $prices->vatPayer && $differ(fn (DraftLine $line) => [$line->vatCode, $line->vatEstimated])) {
            throw new Rejection('vat_code_required', "Položka {$position}: ".self::ASK_RATE);
        }
        // Řečená jednotka a cena jen vyberou řádek, se kterým souhlasí, ať sedí i původ ceny.
        $candidates = array_filter($candidates, fn (DraftLine $line) => $line->unit === $said->unit) ?: $candidates;
        $candidates = array_filter($candidates, fn (DraftLine $line) => $line->unitPrice === $said->unitPrice) ?: $candidates;

        return array_first($candidates);
    }

    /**
     * Co řádku s odkazem do ceníku platí, když řemeslník neřekl jinak: jednotka, cena, sazba, ID, původ a příznak odhadu
     * sazby z potvrzené položky ceníku, jinak z řádku konceptu, který na ni už odkazuje ({@see self::kept()}).
     *
     * @return array{Unit, int, ?string, string, string, bool}
     *
     * @throws Rejection `unknown_price_list_item`
     */
    private static function listed(Reference $reference, int $position, CompanyPrices $prices, ?DraftLine $kept): array
    {
        $item = $prices->item($reference);
        if ($item !== null) {
            return [$item->unit, $item->unit_price, $item->vat_code, $item->id, PriceOrigin::PriceList->value, false];
        }
        $old = $kept ?? throw new Rejection('unknown_price_list_item', sprintf(self::UNKNOWN_ITEM, $position));

        return [$old->unit, $old->unitPrice, $old->vatCode, (string) $old->priceListItemId, $old->origin, $old->vatEstimated];
    }

    /**
     * Odkaz položky do ceníku z `price_list_item_id` (ID, nebo adresa záznamu `price_list/…`), nebo `null` bez něj.
     * Hodnota, která na položku ceníku neukazuje, je neznámá položka, ne volná.
     *
     * @param  array<array-key, mixed>  $line
     */
    private static function reference(array $line): ?Reference
    {
        $given = $line['price_list_item_id'] ?? null;
        if (! is_string($given) || trim($given) === '') {
            return null;
        }

        return new Reference(ItemValue::NAME, RecordAddress::idOf($given, PriceListRecordKind::NAME) ?? $given);
    }

    /**
     * Řečená cena za jednotku v haléřích z čísla, jak zní ({@see MoneyInput}); `null` = cena neřečená. Neplatné číslo je chyba,
     * ne neřečená cena: u položky z ceníku by jinak tiše platila cena z ceníku (review #2065 S1).
     *
     * @throws Rejection `invalid_document_line`, když číslo není částka
     */
    private static function price(mixed $said, int $position): ?int
    {
        if ($said === null) {
            return null;
        }

        return MoneyInput::minorUnits($said) ?? throw new Rejection('invalid_document_line', "Položka {$position}: ".MoneyInput::INVALID);
    }

    /**
     * Cena za jednotku řečená s DPH v základu ceny firmy ({@see CompanyPrices::fromVatInclusive()}); neplátce sazbu nemá
     * a cena zůstane. Základ počítá kód, ne model (#1465).
     *
     * @throws Rejection `amount_out_of_range` s pořadím položky
     */
    private static function withoutVat(int $price, ?string $vatCode, CompanyPrices $prices, int $position): int
    {
        try {
            return $vatCode === null ? $price : $prices->fromVatInclusive($price, $vatCode);
        } catch (Rejection $rejection) {
            throw new Rejection($rejection->reasonCode, "Položka {$position}: ".$rejection->getMessage(), $rejection->data);
        }
    }

    /**
     * Zdroj položky z volání: náklad (ID nebo adresa `costs/…`) a ID položky účtenky podle jejího čísla na dokladu, který
     * náklad má teď ({@see ReceiptLines::idAt()}). Model ID položek neopisuje (#1465, živá zkouška 27).
     *
     * @param  array<array-key, mixed>  $line
     * @return array{?string, ?string}
     *
     * @throws Rejection `invalid_line_source`, když číslo položky není celé číslo, nemá náklad nebo účtenka takovou položku nemá
     */
    private static function source(array $line, int $position): array
    {
        $given = self::text($line['cost_id'] ?? null);
        $costId = $given === null ? null : RecordAddress::idOf($given, CostsRecordKind::NAME) ?? $given;
        $item = $line['receipt_item'] ?? null;
        if ($item === null) {
            return [$costId, null];
        }
        // Číslo položky, které číslem není, nesmí tiše přeúčtovat celý náklad (review #2162 S1); 2.0 i "2" jsou 2.
        // Číslo mimo meze účtenky ({@see ReceiptLinesReading::MAX_LINES}) účtenka nemá; do dotazu nejde (review #2162 L4).
        $item = match (true) {
            is_int($item) => $item,
            is_float($item) && floor($item) === $item => abs($item) <= ReceiptLinesReading::MAX_LINES ? (int) $item : PHP_INT_MAX,
            is_string($item) && ctype_digit(trim($item)) => (int) trim($item),
            default => throw new Rejection('invalid_line_source', sprintf(self::RECEIPT_ITEM_NOT_NUMBER, $position)),
        };
        if ($costId === null || ! Str::isUuid($costId)) {
            throw new Rejection('invalid_line_source', sprintf(self::RECEIPT_ITEM_WITHOUT_COST, $position));
        }
        $id = $item >= 1 && $item <= ReceiptLinesReading::MAX_LINES ? ReceiptLines::idAt($costId, $item) : null;

        return [$costId, $id ?? throw new Rejection('invalid_line_source', sprintf(self::UNKNOWN_RECEIPT_ITEM, $position, $item))];
    }

    /** @param  array<array-key, mixed>  $line */
    private static function saidName(array $line): string
    {
        return is_string($line['name'] ?? null) ? $line['name'] : '';
    }

    /** @param  array<array-key, mixed>  $line */
    private static function saidUnit(array $line): ?Unit
    {
        return Unit::tryFrom(is_string($line['unit'] ?? null) ? $line['unit'] : '');
    }

    /**
     * Řečená sazba; neplátce sazbu nemá.
     *
     * @param  array<array-key, mixed>  $line
     */
    private static function saidVatCode(array $line, CompanyPrices $prices): ?string
    {
        return $prices->vatPayer && is_string($line['vat_code'] ?? null) ? $line['vat_code'] : null;
    }

    /** Neprázdný text bez bílých znaků na okrajích, jinak `null`. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** Množství jako desetinný řetězec; tvar a kladnost ověří položka ({@see DraftLine::forTotals()}). */
    private static function quantity(mixed $quantity): string
    {
        return is_int($quantity) || is_float($quantity) || is_string($quantity) ? trim((string) $quantity) : '';
    }
}
