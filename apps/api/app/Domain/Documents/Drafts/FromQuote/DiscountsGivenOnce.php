<?php

namespace App\Domain\Documents\Drafts\FromQuote;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Support\Database\TransactionLock;

/**
 * Slevy, které se z přijaté nabídky dají jen jednou ({@see AppliedDiscount::givenOnce()}), když se nabídka fakturuje po
 * částech (#2563, zakladatel 31. 12. 2026: „Celá na první faktuře“): kterou z nich už nese vystavená faktura z téže
 * nabídky (`documents.quote_id`), ta na další nepatří. Faktura, kterou dobropisy vrátily celou, slevu uvolní.
 *
 * Koncept slevu nerezervuje: smí ji nést víc rozpracovaných faktur a dostane ji ta, která se vystaví první. Vystavení proto
 * jdou u jedné nabídky za sebou a poslední slovo má {@see self::assertLeft()}. Čte ve firmě z kontextu volajícího.
 */
final readonly class DiscountsGivenOnce
{
    public const string LOCK = 'quote_discounts';

    /** Kód odmítnutí: slevu z konceptu už nese jiná vystavená faktura. */
    public const string GIVEN = 'discount_already_given';

    private const string SAID = 'Sleva %s už je na faktuře %s, na tuhle ji znovu nedávám.';

    /**
     * @param  list<AppliedDiscount>  $left  slevy, které na fakturu patří
     * @param  list<string>  $given  věty o slevách, které už jsou na jiné faktuře
     */
    private function __construct(public array $left, public array $given) {}

    /**
     * Rozdělí slevy `$discounts` faktury z nabídky `$quoteId`; faktura bez nabídky a slevy, které se opakují, zůstanou všechny.
     *
     * @param  list<AppliedDiscount>  $discounts
     *
     * @throws Rejection když se součet dobropisů nevejde do `bigint`
     */
    public static function of(?string $quoteId, array $discounts): self
    {
        if ($quoteId === null || ! array_any($discounts, fn (AppliedDiscount $discount): bool => $discount->givenOnce())) {
            return new self($discounts, []);
        }
        $invoices = Document::query()->where('quote_id', $quoteId)->where('state', Document::ISSUED)->orderBy('seal_no')->get()->all();
        $credited = InvoiceCredits::credited(array_map(fn (Document $invoice): string => $invoice->id, array_values($invoices)));
        $standing = array_filter($invoices, fn (Document $invoice): bool => ! isset($credited[$invoice->id]) || ($invoice->totals['payable'] ?? null) !== -$credited[$invoice->id]);
        $left = [];
        $given = [];
        foreach ($discounts as $discount) {
            $on = $discount->givenOnce() ? array_find($standing, fn (Document $invoice): bool => array_any($invoice->discounts(), fn (AppliedDiscount $carried): bool => $carried->data() === $discount->data())) : null;
            if ($on === null) {
                $left[] = $discount;
            } else {
                $given[] = sprintf(self::SAID, DraftLines::spokenDiscounts([$discount], DraftLines::of($on))[0], IssuedPayment::numberOf($on) ?? '');
            }
        }

        return new self($left, $given);
    }

    /**
     * Koncept `$draft` smí svoje slevy při vystavení nést. Vystavení faktur z téže nabídky jdou od téhle chvíle do konce
     * transakce za sebou, takže dvě souběžná vystavení slevu nedají dvakrát.
     *
     * @throws Rejection {@see self::GIVEN}
     */
    public static function assertLeft(Document $draft): void
    {
        if ($draft->quote_id === null) {
            return;
        }
        TransactionLock::acquire(self::LOCK, $draft->quote_id);
        $given = self::of($draft->quote_id, $draft->discounts())->given;
        if ($given !== []) {
            throw new Rejection(self::GIVEN, implode(' ', $given));
        }
    }
}
