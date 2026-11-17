<?php

namespace App\Domain\Dictation\Preview;

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Units\Quantity\Quantity;
use Illuminate\Support\Facades\Log;

/**
 * Náhled částek bloku z diktátu (`Totals::preview`, návrh §3.3, N14, #115). Řádky bere z bloku
 * podle slotů druhu věty, peníze počítá jen `DocumentTotals` (ADR 0039):
 *
 * - položka z ceníku cenou ceníku v jednotce položky; řečená cena se nečte, rozdíl proti ceníku
 *   je otázka krystalizace (návrh §3.4);
 * - volná položka (hodnota bez odkazu do ceníku) cenou řečenou podle pole `relation`;
 * - DPH a základ ceny firmy ({@see CompanyPrices}).
 *
 * Řádek, jehož částku nejde spočítat (chybí položka, množství nebo cena, cena nejasná, jednotka
 * jiná než v ceníku, nejasný slot, položka mimo potvrzený ceník, sazba nesedí k plátcovství),
 * v součtu není a náhled je neúplný. Pole řádků (`item`, `quantity`, `unit`, `price`) jsou pole
 * řádku s položkou ze `SharedSlots`; druh věty, který některé nemá, má ty řádky neznámé.
 */
final readonly class Totals
{
    public function __construct(private SentenceKinds $kinds, private ValueKinds $values) {}

    /**
     * Náhled pro odpověď diktátu za firmu v aktivním kontextu ({@see CompanyPrices::current()}).
     * `null`, když druh věty bloku řádky nemá (termín, blok před prvním oknem), nebo když náhled
     * odmítl (sazba pro den plnění neplatí, částka mimo rozsah): okno ani konec diktátu kvůli
     * náhledu nespadnou, kód odmítnutí jde do logu.
     */
    public function current(Block $block): ?TotalsPreview
    {
        if ($block->sentenceKind === null || ! $this->kinds->get($block->sentenceKind)->slots()->holdsRows()) {
            return null;
        }

        try {
            return $this->preview($block, CompanyPrices::current());
        } catch (Rejection $rejection) {
            Log::warning('Náhled částek bloku nejde spočítat.', ['code' => $rejection->reasonCode]);

            return null;
        }
    }

    /**
     * Náhled počítá jako bankovní převod, tedy bez hotovostního zaokrouhlení: nezavazuje a způsob
     * platby se volí až u dokladu (rozhodnutí orchestrátora k #115).
     *
     * @throws Rejection když sazba pro den plnění neplatí nebo je částka mimo rozsah (`DocumentTotals`)
     */
    public function preview(Block $block, CompanyPrices $prices): TotalsPreview
    {
        $fields = $block->sentenceKind === null ? [] : array_keys($this->kinds->get($block->sentenceKind)->slots()->rowFields);
        $rows = [];
        $unknown = [];
        $lines = [];

        foreach ($block->rowValues($fields) as $row) {
            /** @var string $rowId */
            $rowId = $row['row_id'];
            $line = $this->unclear($block, $rowId, $fields) ? null : $this->line($row, $prices);

            if ($line === null) {
                $unknown[] = $rowId;
            } else {
                $rows[] = $rowId;
                $lines[] = $line;
            }
        }

        return new TotalsPreview($rows, $unknown, DocumentTotals::compute($lines, $prices->priceBasis, $prices->taxableDate, PaymentMethod::Cashless, $prices->rates));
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
    private function line(array $row, CompanyPrices $prices): ?LineItem
    {
        $item = $row['item'] ?? null;

        if (! is_array($item)) {
            return null;
        }

        /** @var array<string, mixed> $item */
        $reference = $this->values->reference(new SlotValue($item));

        return $reference === null ? $this->spoken($row, $prices) : $this->listed($reference, $row, $prices);
    }

    /**
     * Položka z ceníku cenou ceníku. Jiná řečená jednotka je jiná položka (název a jednotka jsou
     * v ceníku unikátní), proto se taková částka nezná.
     *
     * @param  array<string, mixed>  $row
     */
    private function listed(Reference $reference, array $row, CompanyPrices $prices): ?LineItem
    {
        $item = $prices->item($reference);
        $unit = self::field($row, 'unit', 'value');

        if ($item === null || ($unit !== null && $unit !== $item->unit->value)) {
            return null;
        }

        return $prices->line(self::quantity($row), $item->unit_price, $item->vat_code);
    }

    /**
     * Volná položka cenou řečenou: za jednotku krát množství, za řádek jednou. Vztah určuje jen
     * pole `relation` (návrh §3.4); nejasný vztah částku nedá.
     *
     * TODO(#524): sazba volné položky plátce je výchozí sazba firmy ({@see CompanyPrices::current()}).
     *
     * @param  array<string, mixed>  $row
     */
    private function spoken(array $row, CompanyPrices $prices): ?LineItem
    {
        $amount = self::field($row, 'price', 'amount');
        $quantity = match (self::field($row, 'price', 'relation')) {
            PriceValue::PER_UNIT => self::quantity($row),
            PriceValue::PER_LINE => '1',
            default => null,
        };

        return is_int($amount) ? $prices->line($quantity, $amount, $prices->freeItemVatCode) : null;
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
