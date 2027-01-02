<?php

namespace App\Domain\Documents\Issuance;

use App\Domain\Actions\Rejection;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\FromQuote\DiscountsLeft;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Support\Json\CanonicalJson;
use App\Support\Time\LocalDate;
use LogicException;

/**
 * Obsah, se kterým se doklad vystaví ({@see Issuance}): položky v pořadí, součty z `DocumentTotals`, základ ceny,
 * den plnění, platební podmínky ({@see PaymentTerms}) a u opravného dokladu důvod opravy. Peníze nepočítá: faktura
 * bere položky z konceptu a součty z `DocumentTotals` ({@see fromDraft()}, #1488), řemeslník schvaluje, co viděl,
 * otiskem ({@see digest()}). Položka faktury nese i zdroj přeúčtování (náklad a položku účtenky, #1464), takže ho
 * vystavení převezme a otisk ho váže.
 *
 * @phpstan-type ContentLine array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null, vat_mode: string, vat_rate_bp: int, origin: string, price_list_item_id: string|null, corrected_line_id?: string|null, source_cost_id?: string|null, source_receipt_line_id?: string|null, line_key?: int|null, discounted_line_key?: int|null, discount_no?: int|null, discount_given?: int|null, discount_share?: string|null}
 */
final readonly class DocumentContent
{
    /** Sloupce, kterými řádek souvisí s nabídkou a jejími slevami: náhled je neukazuje a v otisku nejsou ({@see self::digest()}). */
    private const array KEYS = ['line_key', 'discounted_line_key', 'discount_no', 'discount_given', 'discount_share'];

    /** Kód odmítnutí konceptu, který vystavit nejde: bez položek, nebo s odhadnutou sazbou DPH. */
    public const string INCOMPLETE = 'document_incomplete';

    /** Položky s odhadnutou sazbou za důvodem odmítnutí, ať se Bára doptá právě na ně (#1485). TODO(#746): změna textu pro model bez evalu. */
    public const string ESTIMATED = 'Doklad nejde vystavit, dokud u každého řádku není jasná sazba DPH. Sazba DPH je zatím jen odhad výchozí sazbou firmy u položek: %s.';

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
     *                   v `unknown_lines`, pořadí a název i v důvodu), odmítnutí položek a výpočtu ({@see DraftLines::priced()})
     */
    public static function fromDraft(Document $draft, LocalDate $taxableDate, PaymentTerms $payment): self
    {
        $lines = DraftLines::of($draft);
        $estimated = array_keys(array_filter($lines, fn (DraftLine $line) => $line->vatEstimated));
        if ($lines === []) {
            throw new Rejection(self::INCOMPLETE, 'Doklad potřebuje položky.');
        }
        if ($estimated !== []) {
            $named = implode(', ', array_map(fn (int $index) => ($index + 1).'. '.$lines[$index]->name, $estimated));
            throw new Rejection(self::INCOMPLETE, sprintf(self::ESTIMATED, $named), ['unknown_lines' => array_map(fn (int $index) => $index + 1, $estimated)]);
        }

        return self::ofPriced(self::priced($lines, $taxableDate, $payment->method, DiscountsLeft::ofDraft($draft)->left), $taxableDate, $payment);
    }

    /**
     * Položky konceptu s částkami k dni plnění `$taxableDate` s cenami firmy z kontextu, jak je počítá vystavení.
     * Volá ho vystavení ({@see fromDraft()}) i náhled karty (`InvoiceCardInput`), takže karta ukáže tutéž částku.
     *
     * @param  list<DraftLine>  $lines
     * @param  array<int, AppliedDiscount>  $discounts  slevy konceptu, které jsou k dispozici ({@see DiscountsLeft::ofDraft()}); řádky slev z nich dopočítá ocenění
     *
     * @throws Rejection odmítnutí položek, slev a výpočtu ({@see DraftLines::priced()})
     */
    public static function priced(array $lines, LocalDate $taxableDate, PaymentMethod $method, array $discounts = []): DraftLines
    {
        return DraftLines::priced($lines, CompanyPrices::current([], $taxableDate), $taxableDate, $method, $discounts);
    }

    /**
     * Obsah ze spočítaných položek `$priced` ({@see priced()}) s platebními podmínkami `$payment`.
     *
     * @throws Rejection když je částka mimo rozsah (`ExactAmount`)
     */
    public static function ofPriced(DraftLines $priced, LocalDate $taxableDate, PaymentTerms $payment): self
    {
        return new self($priced->content(), $priced->totals, $priced->priceBasis, $taxableDate, $payment);
    }

    /**
     * Otisk toho, co řemeslník v náhledu schvaluje: položky s názvem, množstvím, jednotkou, cenou, režimem, kódem
     * a sazbou DPH (režim říká i to, jestli je firma plátce), rozpis základu a DPH po sazbách, součty, základ ceny,
     * způsob platby, lhůta splatnosti a bankovní účet. Vystavení ho porovná s přepočteným náhledem a podpis ho váže, takže se
     * nevystaví jiný rozpis ani jiné podmínky, ani když částka k úhradě vyjde stejně (u cen s DPH na sazbě nezávisí,
     * hotovost bez haléřů se nezaokrouhlí). Den plnění v něm není: náhled ho neukazuje. Klíče řádků (#2563) v něm taky
     * nejsou: říkají, která položka to je, ne co řemeslník schvaluje, a karty založené před nimi platí dál.
     */
    public function digest(): string
    {
        $lines = array_map(fn (array $line): array => array_diff_key($line, array_flip(self::KEYS)), $this->lines);

        return hash('sha256', CanonicalJson::encode(['lines' => $lines, 'totals' => $this->totals->toArray(), 'price_basis' => $this->priceBasis, 'payment' => $this->payment->toArray()]));
    }
}
