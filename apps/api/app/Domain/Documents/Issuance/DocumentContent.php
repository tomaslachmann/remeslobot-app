<?php

namespace App\Domain\Documents\Issuance;

use App\Domain\Actions\Rejection;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\PaymentMethod;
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
     * Obsah z položek konceptu `$draft` ({@see DraftLines}; #1487) ve firmě z kontextu, uvnitř transakce vystavení.
     * Položky převezme přesně, jak jsou uložené; režim i sazbu ověří a součty spočítá `DocumentTotals` znovu k dni
     * plnění `$taxableDate` se způsobem platby z `$payment`, takže sazba (výběr i platnost kódu) je ta ke dni plnění
     * a firma, která mezitím přestala být plátce, se sazbou nevystaví. Položku s odhadnutou sazbou doklad nepřevezme
     * (zakladatel 25. 11. 2026: „Zeptat se na sazbu (Doporučeno)“). Z téhož obsahu vzniká náhled pro řemeslníka
     * i vystavení (`IssueDocument`).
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

        return self::ofLines($lines, $taxableDate, $payment);
    }

    /**
     * Náhled konceptu `$draft` pro kartu vystavení (#1160): týž obsah jako {@see fromDraft()} se stejnými platebními
     * podmínkami, ale položku s odhadnutou sazbou neodmítne, takže karta ukáže i koncept, který se zatím nevystaví
     * (sazbu Bára doptá, #1485). Otisk takového náhledu vystavení nepustí (`document_incomplete`).
     *
     * @throws Rejection `document_lines_required` (koncept bez položek), odmítnutí položek a výpočtu ({@see DraftLines::priced()})
     */
    public static function previewOfDraft(Document $draft, LocalDate $taxableDate, PaymentTerms $payment): self
    {
        return self::ofLines(DraftLines::of($draft), $taxableDate, $payment);
    }

    /**
     * @param  list<DraftLine>  $lines
     *
     * @throws Rejection
     */
    private static function ofLines(array $lines, LocalDate $taxableDate, PaymentTerms $payment): self
    {
        $priced = DraftLines::priced($lines, CompanyPrices::current([], $taxableDate), $taxableDate, $payment->method);

        return new self($priced->content(), $priced->totals, $priced->priceBasis, $taxableDate, $payment);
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
