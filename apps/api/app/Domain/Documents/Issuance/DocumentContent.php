<?php

namespace App\Domain\Documents\Issuance;

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Dictation\Preview\PricedLine;
use App\Domain\Dictation\Preview\TotalsPreview;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Units\Unit;
use App\Support\Json\CanonicalJson;
use App\Support\Time\LocalDate;
use LogicException;

/**
 * Obsah, se kterým se doklad vystaví ({@see Issuance}): položky v pořadí, součty z `DocumentTotals`, základ ceny,
 * den plnění, platební podmínky ({@see PaymentTerms}) a u opravného dokladu důvod opravy. Peníze nepočítá: faktura
 * bere položky z konceptu a součty z `DocumentTotals` ({@see fromDraft()}, #1488), řemeslník schvaluje, co viděl,
 * otiskem ({@see digest()}).
 *
 * @phpstan-type ContentLine array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null, vat_mode: string, vat_rate_bp: int, origin: string, price_list_item_id: string|null, corrected_line_id?: string|null}
 */
final readonly class DocumentContent
{
    /** Nejdelší název položky; stejnou mez hlídá CHECK `document_lines_name_check`. */
    public const int NAME_LIMIT = 500;

    /** Nejdelší důvod opravy; stejnou mez hlídá CHECK `documents_correction_reason_check`. */
    public const int REASON_LIMIT = 1000;

    /**
     * @param  non-empty-list<ContentLine>  $lines  položky ve tvaru sloupců `document_lines`
     * @param  ComputedTotals  $totals  součty týchž položek ve stejném pořadí, spočítané se způsobem platby z `$payment`
     * @param  string  $priceBasis  jméno modulu z `PriceBases`
     * @param  string|null  $correctionReason  důvod opravy dokladu, který opravuje jiný (§ 45 ZDPH), bez bílých znaků na okrajích; jinak `null`
     *
     * @throws LogicException když součty nejsou spočítané se způsobem platby z `$payment`: zapečetil by se
     *                        bezhotovostní doklad se zaokrouhlením hotovosti nebo hotovostní s haléři k úhradě.
     *                        Obecná mez je {@see PaymentMethod::fitsRounding()}; přesné zaokrouhlení podle typu
     *                        dokladu hlídá `Issuance` (`DocumentType::payableFits()`).
     * @throws Rejection když je částka mimo rozsah (`ExactAmount`)
     */
    public function __construct(public array $lines, public ComputedTotals $totals, public string $priceBasis, public LocalDate $taxableDate, public PaymentTerms $payment, public ?string $correctionReason = null)
    {
        if (! $payment->method->fitsRounding($totals->total, $totals->payable)) {
            throw new LogicException('Součty dokladu nejsou spočítané se způsobem platby dokladu.');
        }
    }

    /**
     * Obsah z úplného náhledu částek. Položka z ceníku nese svou položku ceníku i s řečenou cenou (`origin: said`,
     * #1224). Cena za celý řádek je jedna položka v jednotce `lump_sum` s množstvím 1, tedy přesně to, co spočítal
     * náhled; volnou položku s cenou za jednotku bez řečené jednotky odmítne (rozhodnutí orchestrátora 22. 11. 2026).
     * Náhled musí být spočítaný se způsobem platby z `$payment` (hotovost zaokrouhlí částku k úhradě).
     * TODO(#1160): převod řádků náhledu na položky, ze kterého zapíše hotový diktát položky do konceptu faktury;
     * vystavení ho od #1488 nevolá.
     *
     * @throws Rejection `document_incomplete`, `invalid_document_line`
     */
    public static function fromPreview(TotalsPreview $preview, LocalDate $taxableDate, PaymentTerms $payment): self
    {
        if (! $preview->complete() || $preview->rows === []) {
            throw new Rejection('document_incomplete', 'Doklad nejde vystavit, dokud nejde spočítat každý řádek.', ['unknown_rows' => $preview->unknownRows]);
        }
        self::assertNoEstimatedVat($preview);
        $lines = [];

        foreach ($preview->pricedLines as $index => $priced) {
            $name = $priced->item !== null ? $priced->item->name : $priced->saidName;
            $unit = $priced->relation === PriceValue::PER_LINE
                ? Unit::LumpSum
                : ($priced->item !== null ? $priced->item->unit : Unit::tryFrom($priced->saidUnit ?? ''));

            if ($name === null || mb_strlen($name) > self::NAME_LIMIT || $unit === null) {
                throw new Rejection('invalid_document_line', 'Položka dokladu potřebuje název do 500 znaků a jednotku.', ['row_id' => $preview->rows[$index]]);
            }
            $lines[] = [
                'name' => $name,
                'quantity' => $priced->line->quantity,
                'unit' => $unit->value,
                'unit_price' => $priced->line->unitPrice,
                'vat_code' => $priced->line->vatCode,
                'vat_mode' => $priced->line->vatMode,
                'vat_rate_bp' => $preview->totals->lines[$index]['vat_rate_bp'],
                'origin' => $priced->origin->value,
                'price_list_item_id' => $priced->item?->id,
            ];
        }

        return $lines === [] ? throw new Rejection('document_incomplete', 'Doklad potřebuje položky.') : new self($lines, $preview->totals, $preview->priceBasis, $taxableDate, $payment);
    }

    /**
     * Obsah z položek konceptu `$draft` ({@see DraftLines}; #1487) ve firmě z kontextu, uvnitř transakce vystavení.
     * Položky převezme přesně, jak jsou uložené; režim i sazbu ověří a součty spočítá `DocumentTotals` znovu k dni
     * plnění `$taxableDate` se způsobem platby z `$payment`, takže sazba (výběr i platnost kódu) je ta ke dni plnění
     * a firma, která mezitím přestala být plátce, se sazbou nevystaví. Položku s odhadnutou sazbou doklad nepřevezme,
     * jako u náhledu ({@see assertNoEstimatedVat()}). Z téhož obsahu vzniká náhled pro řemeslníka i vystavení
     * (`IssueDocument`).
     *
     * @throws Rejection `document_incomplete` (koncept bez položek, odhadnutá sazba; pořadí takových položek
     *                   v `unknown_lines`), odmítnutí položek a výpočtu ({@see DraftLines::priced()})
     */
    public static function fromDraft(Document $draft, LocalDate $taxableDate, PaymentTerms $payment): self
    {
        $lines = DraftLines::of($draft);
        $estimated = array_keys(array_filter($lines, fn (DraftLine $line) => $line->vatEstimated));
        if ($lines === []) {
            throw new Rejection('document_incomplete', 'Doklad potřebuje položky.');
        }
        if ($estimated !== []) {
            throw new Rejection('document_incomplete', 'Doklad nejde vystavit, dokud u každého řádku není jasná sazba DPH.', ['unknown_lines' => array_map(fn (int $index) => $index + 1, $estimated)]);
        }
        $priced = DraftLines::priced($lines, CompanyPrices::current([], $taxableDate), $taxableDate, $payment->method);

        return new self($priced->content(), $priced->totals, $priced->priceBasis, $taxableDate, $payment);
    }

    /**
     * Sazbu, kterou náhled jen odhadl (výchozí sazba firmy u volné položky plátce), doklad nepřevezme: řádek je
     * neúplný jako dřív (zakladatel 25. 11. 2026: „Zeptat se na sazbu (Doporučeno)“).
     * TODO(#1485): Bára se na sazbu takového řádku doptá; do té doby vystavení odmítne.
     *
     * @throws Rejection `document_incomplete`
     */
    private static function assertNoEstimatedVat(TotalsPreview $preview): void
    {
        $estimated = array_keys(array_filter($preview->pricedLines, fn (PricedLine $priced) => $priced->vatEstimated));

        if ($estimated !== []) {
            throw new Rejection('document_incomplete', 'Doklad nejde vystavit, dokud u každého řádku není jasná sazba DPH.', ['unknown_rows' => array_map(fn (int $index) => $preview->rows[$index], $estimated)]);
        }
    }

    /**
     * Otisk toho, co řemeslník v náhledu schvaluje: položky s názvem, množstvím, jednotkou, cenou, režimem, kódem
     * a sazbou DPH (režim říká i to, jestli je firma plátce), rozpis základu a DPH po sazbách, součty, základ ceny,
     * způsob platby, lhůta splatnosti a bankovní účet. Vystavení ho porovná s přepočteným náhledem a podpis ho váže, takže se
     * nevystaví jiný rozpis ani jiné podmínky, ani když částka k úhradě vyjde stejně (u cen s DPH na sazbě nezávisí,
     * hotovost bez haléřů se nezaokrouhlí). Den plnění v něm není: náhled ho neukazuje.
     */
    public function digest(): string
    {
        return hash('sha256', CanonicalJson::encode(['lines' => $this->lines, 'totals' => $this->totals->toArray(), 'price_basis' => $this->priceBasis, 'payment' => $this->payment->toArray()]));
    }
}
