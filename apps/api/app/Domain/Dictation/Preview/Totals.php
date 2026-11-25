<?php

namespace App\Domain\Dictation\Preview;

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\PricedSentence;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Units\Quantity\Quantity;
use Illuminate\Support\Facades\Log;

/**
 * Náhled částek bloku z diktátu (`Totals::preview`, návrh §3.3, N14, #115). Řádky bere z bloku
 * podle slotů druhu věty, peníze počítá jen `DocumentTotals` (ADR 0039):
 *
 * - položka z ceníku cenou ceníku v jednotce položky; když řemeslník řekl jinou cenu, platí řečená, jen pro
 *   tenhle doklad a bez otázky, a řádek to nese ({@see PricedLine}; rozhodnutí zakladatele 18. 11. 2026 v #1162:
 *   „Vzít 380 bez otázky a označit“). Potvrzením je schválení dokladu; ceník se tím nemění;
 * - volná položka (hodnota bez odkazu do ceníku) cenou řečenou podle pole `relation`;
 * - DPH a základ ceny firmy ({@see CompanyPrices}).
 *
 * Řádek, jehož částku nejde spočítat (chybí položka, množství nebo cena, cena nejasná, záporná
 * nebo nad mezí ceny, jednotka jiná než v ceníku, nejasný slot, položka mimo potvrzený ceník,
 * sazba nesedí k plátcovství nebo ke dni plnění neplatí), v součtu není a náhled je neúplný.
 * Pole řádků (`item`, `quantity`, `unit`, `price`) jsou pole řádku s položkou ze `SharedSlots`;
 * druh věty, který některé nemá, má ty řádky neznámé.
 */
final readonly class Totals
{
    public function __construct(private SentenceKinds $kinds, private ValueKinds $values) {}

    /**
     * Náhled pro odpověď diktátu za firmu v aktivním kontextu ({@see CompanyPrices::current()}).
     * `null`, když druh věty bloku náhled nemá ({@see PricedSentence}; termín, položka ceníku,
     * blok před prvním oknem), nebo když náhled odmítl (součet mimo rozsah): okno ani konec
     * diktátu kvůli náhledu nespadnou, kód odmítnutí jde do logu. Způsob platby `$paymentMethod` volí doklad
     * ({@see preview()}).
     */
    public function current(Block $block, PaymentMethod $paymentMethod = PaymentMethod::Cashless): ?TotalsPreview
    {
        if ($block->sentenceKind === null || ! $this->kinds->get($block->sentenceKind) instanceof PricedSentence) {
            return null;
        }

        try {
            return $this->preview($block, CompanyPrices::current($this->references($block)), $paymentMethod);
        } catch (Rejection $rejection) {
            Log::warning('Náhled částek bloku nejde spočítat.', ['code' => $rejection->reasonCode]);

            return null;
        }
    }

    /**
     * Náhled diktátu počítá jako bankovní převod, tedy bez hotovostního zaokrouhlení: nezavazuje a způsob
     * platby se volí až u dokladu (rozhodnutí orchestrátora k #115). Vystavení dokladu předá zvolený způsob
     * platby (`$paymentMethod`), takže hotovost má částku k úhradě zaokrouhlenou na koruny (#271).
     *
     * @throws Rejection když je částka mimo rozsah (`DocumentTotals`)
     */
    public function preview(Block $block, CompanyPrices $prices, PaymentMethod $paymentMethod = PaymentMethod::Cashless): TotalsPreview
    {
        $fields = $this->fields($block);
        $rows = [];
        $unknown = [];
        $lines = [];
        $priced = [];
        $pricedLines = [];
        $listPrices = [];

        foreach ($block->rowValues($fields) as $row) {
            /** @var string $rowId */
            $rowId = $row['row_id'];
            $line = $this->unclear($block, $rowId, $fields) ? null : $this->line($row, $prices);

            if ($line === null) {
                $unknown[] = $rowId;
            } else {
                $rows[] = $rowId;
                $lines[] = $line->line;
                $priced[] = $line->price();
                $pricedLines[] = $line;
                $listPrices += $line->listPrice === null ? [] : [$rowId => $line->listPrice];
            }
        }

        return new TotalsPreview($rows, $unknown, $prices->priceBasis, $priced, DocumentTotals::compute($lines, $prices->priceBasis, $prices->taxableDate, $paymentMethod, $prices->rates), $listPrices, $pricedLines);
    }

    /** @return list<string> pole řádků druhu věty bloku */
    private function fields(Block $block): array
    {
        return $block->sentenceKind === null ? [] : array_keys($this->kinds->get($block->sentenceKind)->slots()->rowFields);
    }

    /**
     * Odkazy z položek řádků bloku: z ceníku se načtou jen ty.
     *
     * @return list<Reference>
     */
    private function references(Block $block): array
    {
        $references = [];

        foreach ($block->rowValues($this->fields($block)) as $row) {
            $item = self::item($row);
            $reference = $item === null ? null : $this->values->reference($item);

            if ($reference !== null) {
                $references[] = $reference;
            }
        }

        return $references;
    }

    /**
     * Čeká některé pole řádku na odpověď řemeslníka? Hodnota nejasného slotu neplatí.
     *
     * @param  list<string>  $fields
     */
    private function unclear(Block $block, string $rowId, array $fields): bool
    {
        foreach ($fields as $field) {
            if ($block->slot(RowSlot::key($rowId, $field))->state === SlotState::Unclear) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $row */
    private function line(array $row, CompanyPrices $prices): ?PricedLine
    {
        $item = self::item($row);

        if ($item === null) {
            return null;
        }

        $reference = $this->values->reference($item);

        return $reference === null ? $this->spoken($row, $prices) : $this->listed($reference, $row, $prices);
    }

    /**
     * Položka z ceníku: cenou ceníku, nebo řečenou cenou, když ji řemeslník řekl jinou. Jiná řečená jednotka je jiná
     * položka ({@see PriceListItem::matchesUnit()}), proto se taková částka nezná.
     *
     * Řečená cena platí jen pro tenhle doklad a řádek ji nese vedle ceny ceníku. Cena řečená za jednotku ve výši
     * ceníku je cena ceníku. Řečená cena, se kterou počítat nejde ({@see said()}: nejasný vztah, mimo mez), cenu
     * ceníku tiše nevrátí: řádek je neznámý, ať řemeslník neschválí jinou částku, než řekl.
     *
     * TODO(#746): eval případ, co model dává do `price` u položky z ceníku: cena neřečena → pole prázdné, ne
     * dopočítaný součet řádku ani nula (pokyn diktátu mluví o `price` jen u volné položky).
     *
     * @param  array<string, mixed>  $row
     */
    private function listed(Reference $reference, array $row, CompanyPrices $prices): ?PricedLine
    {
        $item = $prices->item($reference);
        $unit = self::field($row, 'unit', 'value');

        if ($item === null || ! $item->matchesUnit(is_string($unit) ? $unit : null)) {
            return null;
        }
        /** @var array<string, mixed>|scalar|null $price */
        $price = $row['price'] ?? null;

        // Cena ceníku jen bez řečené ceny, nebo když je řečená stejná. Cokoli jiného v poli ceny (i bez částky nebo
        // s částkou, která není celé číslo) je řečená cena: buď se s ní počítat dá, nebo je řádek neznámý.
        if ($price !== null && ! (is_array($price) && PriceValue::isListPrice($price, $item->unit_price))) {
            return $this->said($row, $prices, $item->vat_code, $item);
        }
        $line = $prices->line(self::quantity($row), $item->unit_price, $item->vat_code);
        // Původ ceny pro kontrolu proti ceníku (#99) jen bez řečené ceny: cenu, kterou řemeslník řekl, změna ceníku
        // nemění, i když se ceníku rovnala (#1162).

        return $line === null ? null : new PricedLine($line, PriceOrigin::PriceList, PriceValue::PER_UNIT, listPrice: $price === null ? new PreviewedPrice($item->id, $item->unit_price) : null, item: $item);
    }

    /**
     * Volná položka cenou řečenou ({@see said()}) a výchozí sazbou firmy ({@see CompanyPrices::$freeItemVatCode}).
     * Sazbu plátce nikdo neřekl, proto je odhad ({@see PricedLine::$vatEstimated}).
     *
     * @param  array<string, mixed>  $row
     */
    private function spoken(array $row, CompanyPrices $prices): ?PricedLine
    {
        return $this->said($row, $prices, $prices->freeItemVatCode, null, vatEstimated: $prices->freeItemVatCode !== null);
    }

    /**
     * Řádek cenou řečenou: za jednotku krát množství, za řádek jednou. Vztah určuje jen pole `relation`
     * (návrh §3.4); nejasný vztah částku nedá a druh věty se na něj ptá (`PriceRelationUnclearRule`). Cena mimo mez
     * ceny ceníku ({@see PriceListItem::isPrice()}) částku nedá taky: záporná cena není sleva (slevy jsou na
     * potvrzení) a halucinovaná obří cena nesmí shodit celý náhled.
     *
     * @param  array<string, mixed>  $row
     * @param  PriceListItem|null  $listed  položka ceníku, když je řádek položka z ceníku
     * @param  bool  $vatEstimated  sazba `$vatCode` je odhad
     */
    private function said(array $row, CompanyPrices $prices, ?string $vatCode, ?PriceListItem $listed, bool $vatEstimated = false): ?PricedLine
    {
        $amount = self::field($row, 'price', 'amount');
        $relation = self::field($row, 'price', 'relation');
        $quantity = match ($relation) {
            PriceValue::PER_UNIT => self::quantity($row),
            PriceValue::PER_LINE => '1',
            default => null,
        };
        if (! is_int($amount) || ! is_string($relation) || ! PriceListItem::isPrice($amount)) {
            return null;
        }
        $line = $prices->line($quantity, $amount, $vatCode);

        $item = self::item($row);
        $unit = self::field($row, 'unit', 'value');

        return $line === null ? null : new PricedLine($line, PriceOrigin::Said, $relation, $listed?->unit_price, item: $listed, saidName: $listed !== null || $item === null ? null : $this->values->rowName($item), saidUnit: is_string($unit) ? $unit : null, vatEstimated: $vatEstimated);
    }

    /**
     * Kladné množství jako desetinný řetězec pro výpočet; `null` bez množství. Množství ≤ 0 je
     * v krystalizaci otázka, ne dobropis.
     *
     * @param  array<string, mixed>  $row
     */
    private static function quantity(array $row): ?string
    {
        $value = self::field($row, 'quantity', 'value');

        return (is_int($value) || is_float($value)) && $value > 0 ? (new Quantity($value))->decimal() : null;
    }

    /**
     * Hodnota pole `item` řádku; `null`, když řádek položku nemá.
     *
     * @param  array<string, mixed>  $row
     */
    private static function item(array $row): ?SlotValue
    {
        $item = $row['item'] ?? null;

        /** @var array<string, mixed>|null $item */
        return is_array($item) ? new SlotValue($item) : null;
    }

    /**
     * Pole strukturované hodnoty v poli řádku (`SlotValue::$data`); `null`, když pole není.
     *
     * @param  array<string, mixed>  $row
     */
    private static function field(array $row, string $field, string $key): mixed
    {
        $value = $row[$field] ?? null;

        return is_array($value) ? $value[$key] ?? null : null;
    }
}
