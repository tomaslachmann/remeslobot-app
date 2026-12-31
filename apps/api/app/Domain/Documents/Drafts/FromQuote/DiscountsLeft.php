<?php

namespace App\Domain\Documents\Drafts\FromQuote;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\Remaining\RemainingInvoice;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Kolik ze slev přijaté nabídky na další fakturu z ní ještě zbývá (#2563, zakladatel 31. 12. 2026: „Celá na první
 * faktuře“ a „Díl slevy se vrátí“). Jeden princip pro faktury po částech, storna i nové vyfakturování:
 *
 *     k dispozici = sleva z nabídky − to, co nesou její řádky na vystavených fakturách po dobropisech
 *
 * Kolik ze slevy řádek dal, na něm stojí od výpočtu (`document_lines.discount_no`, `discount_given`) a s dobropisy klesá
 * ({@see RemainingInvoice::discountsGiven()}). Sleva, která se opakuje (procenta), je k dispozici vždy celá.
 *
 * Koncept drží všechny slevy z nabídky a slevu nerezervuje: k dispozici se počítá při každém ocenění, takže co se uvolní
 * nebo rozdá mezitím, se projeví. Poslední slovo má vystavení, u jedné nabídky jdou za sebou ({@see self::lock()}).
 * Čte ve firmě z kontextu volajícího.
 */
final readonly class DiscountsLeft
{
    public const string LOCK = 'quote_discounts';

    /** Kód odmítnutí: slevu z konceptu už nese jiná vystavená faktura. */
    public const string GIVEN = 'discount_already_given';

    private const string SAID = 'Sleva %s už je na faktuře %s, na tuhle ji znovu nedávám.';

    /**
     * @param  array<int, AppliedDiscount>  $left  co z každé slevy je k dispozici, podle jejího pořadí v nabídce; rozdaná chybí
     * @param  array<int, list<string>>  $given  věty o tom, co z ní už nesou jiné faktury
     */
    private function __construct(public array $left, private array $given) {}

    /**
     * Co zbývá ze slev `$discounts` nabídky `$quoteId`; bez nabídky všechny celé.
     *
     * @param  list<AppliedDiscount>  $discounts  všechny slevy nabídky v pořadí
     */
    public static function of(?string $quoteId, array $discounts): self
    {
        try {
            return self::computed($quoteId, $discounts);
        } catch (Rejection $rejection) {
            throw new LogicException('Součty vystavených faktur se do rozsahu částek vešly.', previous: $rejection);
        }
    }

    /**
     * @param  list<AppliedDiscount>  $discounts
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    private static function computed(?string $quoteId, array $discounts): self
    {
        if ($quoteId === null || ! array_any($discounts, fn (AppliedDiscount $discount): bool => $discount->givenOnce())) {
            return new self($discounts, []);
        }
        $invoices = Document::query()->where('quote_id', $quoteId)->where('state', Document::ISSUED)->orderBy('seal_no')->get()->all();
        $carried = array_map(fn (Document $invoice): array => RemainingInvoice::of($invoice)->discountsGiven(), $invoices);
        $left = [];
        $given = [];
        foreach ($discounts as $index => $discount) {
            $amounts = $discount->givenOnce() ? array_filter(array_map(fn (array $of): int => $of[$index + 1] ?? 0, $carried)) : [];
            $left[$index] = $discount->reducedTo($discount->discount->value() - ExactAmount::sum(array_values($amounts)));
            foreach ($amounts as $at => $amount) {
                $on = $discount->reducedTo($amount);
                $given[$index][] = sprintf(self::SAID, DraftLines::spokenDiscounts($on === null ? [] : [$on], DraftLines::of($invoices[$at]))[0] ?? '', IssuedPayment::numberOf($invoices[$at]) ?? '');
            }
        }

        return new self(array_filter($left), $given);
    }

    public static function ofDraft(Document $draft): self
    {
        return self::of($draft->quote_id, $draft->discounts());
    }

    /**
     * Věty o slevách nabídky, které už zčásti nebo celé nesou jiné faktury.
     *
     * @return list<string>
     */
    public function given(): array
    {
        return array_merge(...array_values($this->given));
    }

    /**
     * Slevy k dispozici, které na dokladu s položkami `$lines` jsou: z celé nabídky a na položky, které na něm jsou.
     *
     * @param  list<DraftLine>  $lines
     * @return list<AppliedDiscount>
     */
    public function on(array $lines): array
    {
        return array_values(array_filter($this->left, fn (AppliedDiscount $discount): bool => self::applies($discount, $lines)));
    }

    /**
     * Zapsaný koncept `$draft` nese jinou slevu, než jaká je teď k dispozici: jiná faktura ji mezitím dostala, nebo dobropis
     * uvolnil.
     */
    public static function changedSince(Document $draft): bool
    {
        $left = self::ofDraft($draft)->left;
        $stored = self::stored($draft);
        $lines = DraftLines::of($draft);

        return array_any($draft->discounts(), fn (AppliedDiscount $discount, int $index): bool => $discount->givenOnce() && self::applies($discount, $lines)
            && ($stored[$index + 1] ?? 0) !== (isset($left[$index]) ? $left[$index]->discount->value() : 0));
    }

    /**
     * Věty o slevách, které zapsaný koncept `$draft` nese a jiná faktura je mezitím dostala.
     *
     * @return list<string>
     */
    public static function takenFrom(Document $draft): array
    {
        $now = self::ofDraft($draft);
        $stored = self::stored($draft);
        $taken = array_filter($now->given, fn (int $index): bool => ($stored[$index + 1] ?? 0) > (isset($now->left[$index]) ? $now->left[$index]->discount->value() : 0), ARRAY_FILTER_USE_KEY);

        return array_merge(...array_values($taken));
    }

    /**
     * Vystavení faktur z téže nabídky jdou od téhle chvíle do konce transakce za sebou, takže dvě souběžná vystavení slevu
     * nedají dvakrát.
     */
    public static function lock(Document $draft): void
    {
        if ($draft->quote_id !== null) {
            TransactionLock::acquire(self::LOCK, $draft->quote_id);
        }
    }

    /**
     * Důvod, proč se částka konceptu `$draft` od karty změnila, když je to sleva, kterou mezitím dostala jiná faktura.
     *
     * @throws Rejection {@see self::GIVEN}
     */
    public static function assertNotTaken(Document $draft): void
    {
        $taken = self::takenFrom($draft);
        if ($taken !== []) {
            throw new Rejection(self::GIVEN, implode(' ', $taken));
        }
    }

    /** @param  list<DraftLine>  $lines */
    private static function applies(AppliedDiscount $discount, array $lines): bool
    {
        $key = $discount->target->itemKey();

        return $key === null || array_any($lines, fn (DraftLine $line): bool => $line->key === $key);
    }

    /** @return array<int, int> kolik z každé slevy (pořadí od 1) nesou zapsané řádky konceptu */
    private static function stored(Document $draft): array
    {
        /** @var array<int, int> $stored */
        $stored = DB::table('document_lines')->where('document_id', $draft->id)->whereNotNull('discount_no')->groupBy('discount_no')
            ->selectRaw('discount_no, sum(discount_given)::bigint as given')->pluck('given', 'discount_no')->all();

        return $stored;
    }
}
