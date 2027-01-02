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
use App\Domain\Quotes\Quote;
use App\Support\Database\TransactionLock;
use Illuminate\Database\Query\Builder;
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
 * Pevná sleva řečená bez DPH má k dispozici díl každé sazby zvlášť, jak ji rozdělila přijatá nabídka
 * ({@see AppliedDiscount::splitByRate()}); uvnitř sazby je zase celá na první faktuře. Díl patří položkám, které tu sazbu měly
 * v nabídce, a odečte se v sazbě, kterou mají na faktuře: oprava sazby slevu, kterou zákazník přijal, nesebere.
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
        $quoted = array_any($discounts, fn (AppliedDiscount $discount): bool => $discount->splitByRate()) ? self::quoted($quoteId) : [];
        $rates = $quoted === [] ? [] : self::rates($quoteId);
        $left = $discounts;
        $given = [];
        foreach (array_filter($discounts, fn (AppliedDiscount $discount): bool => $discount->givenOnce()) as $index => $discount) {
            $amounts = $discount->splitByRate() ? $quoted[$index + 1] ?? [] : $discount->amounts();
            foreach ($carried as $at => $of) {
                $on = $discount->withAmounts($of[$index + 1] ?? []);
                if ($on === null) {
                    continue;
                }
                foreach ($on->amounts() as $code => $amount) {
                    $amounts[$code] = ExactAmount::subtract($amounts[$code] ?? 0, $amount);
                }
                $given[$index][] = sprintf(self::SAID, DraftLines::spokenDiscounts([$on], DraftLines::of($invoices[$at]))[0] ?? '', IssuedPayment::numberOf($invoices[$at]) ?? '');
            }
            $left[$index] = $discount->withAmounts($amounts, $rates);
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
     * Slevy k dispozici, které na dokladu s položkami `$lines` jsou: na položky, které na něm jsou, a z celé nabídky, ta
     * dělená mezi sazby jen z dílů, jejichž položky na něm jsou. Klíč je pořadí v nabídce.
     *
     * @param  list<DraftLine>  $lines
     * @return array<int, AppliedDiscount>
     */
    public function on(array $lines): array
    {
        $keys = array_map(fn (DraftLine $line): ?int => $line->key, $lines);
        $applied = array_filter($this->left, fn (AppliedDiscount $discount): bool => $discount->target->itemKey() === null || in_array($discount->target->itemKey(), $keys, true));

        return array_filter(array_map(fn (AppliedDiscount $discount): ?AppliedDiscount => $discount->within(array_map(fn (DraftLine $line): string => $discount->shareOf($line->key, $line->vatCode), $lines)), $applied));
    }

    /**
     * Čím se slevy v korunách, které nese zapsaný koncept `$draft`, liší od těch, které jsou teď k dispozici: jestli vůbec
     * (`changed`; jiná faktura je mezitím dostala, nebo je dobropis uvolnil) a věty o těch, které dostala jiná (`taken`).
     *
     * @return array{changed: bool, taken: list<string>}
     */
    public static function change(Document $draft): array
    {
        $now = self::ofDraft($draft);
        $on = $now->on(DraftLines::of($draft));
        $stored = self::stored($draft);
        $changed = false;
        $taken = [];
        foreach (array_filter($draft->discounts(), fn (AppliedDiscount $discount): bool => $discount->givenOnce()) as $index => $discount) {
            $was = $discount->withAmounts($stored[$index + 1] ?? [])?->amounts() ?? [];
            $is = isset($on[$index]) ? $on[$index]->amounts() : [];
            if (array_any($was, fn (int $amount, string $code): bool => $amount > ($is[$code] ?? 0))) {
                array_push($taken, ...$now->given[$index] ?? []);
            }
            // Pořadí sazeb nerozhoduje.
            $changed = $changed || $was != $is;
        }

        return ['changed' => $changed, 'taken' => $taken];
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
        $taken = self::change($draft)['taken'];
        if ($taken !== []) {
            throw new Rejection(self::GIVEN, implode(' ', $taken));
        }
    }

    /** @return array<int, array<string, int>> kolik z každé slevy (pořadí od 1) nesou z kterého dílu zapsané řádky konceptu */
    private static function stored(Document $draft): array
    {
        return self::byShare(DB::table('document_lines')->where('document_id', $draft->id), 'discount_share');
    }

    /** @return array<int, array<string, int>> kolik z každé slevy (pořadí od 1) dala které sazbě přijatá verze nabídky */
    private static function quoted(string $quoteId): array
    {
        return self::byShare(self::quoteLines($quoteId), 'vat_code');
    }

    /** @return array<int, string> kód sazby položek přijaté verze nabídky podle klíče řádku */
    private static function rates(string $quoteId): array
    {
        /** @var array<int, string|null> $codes */
        $codes = self::quoteLines($quoteId)->whereNotNull('line_key')->pluck('vat_code', 'line_key')->all();

        return array_map(fn (?string $code): string => $code ?? '', $codes);
    }

    private static function quoteLines(string $quoteId): Builder
    {
        return DB::table('quote_lines')->where('revision_id', Quote::query()->whereKey($quoteId)->select('accepted_revision_id'));
    }

    /**
     * @param  'discount_share'|'vat_code'  $share
     * @return array<int, array<string, int>>
     */
    private static function byShare(Builder $lines, string $share): array
    {
        $amounts = [];
        /** @var object{discount_no: int, share: string|null, discount_given: int} $row */
        foreach ($lines->whereNotNull('discount_no')->orderBy('position')->get(['discount_no', "{$share} as share", 'discount_given']) as $row) {
            $amounts[$row->discount_no][$row->share ?? ''] = ($amounts[$row->discount_no][$row->share ?? ''] ?? 0) + $row->discount_given;
        }

        return $amounts;
    }
}
