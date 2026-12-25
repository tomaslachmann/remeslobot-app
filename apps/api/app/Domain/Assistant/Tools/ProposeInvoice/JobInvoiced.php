<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Job;

/**
 * Co je na zakázce už vyfakturováno, jednou větou pro model u další faktury (#1506, UC-12 story #51; zakladatel
 * 27. 11. 2026: „Říct jednou větou“). Částka je čistá: vystavené faktury zakázky ({@see JobDocumentChoice::issued()},
 * {@see IssuedPayment}) minus dobropisy k nim ({@see InvoiceCredits::credited()}); počet je počet vystavených faktur
 * (rozhodnutí orchestrátora k review #1658 S5). Jen informace z kódu, žádné varování ani otázka. Zakázka bez vystavené
 * faktury větu nemá. Volá se ve firmě tahu.
 */
final class JobInvoiced
{
    /** Samotný fakt, i pro volání, ze kterého faktura nevznikla. TODO(#746): změna textu pro model bez evalu. */
    private const string FACT = ' Na zakázce „%s“ je už vyfakturováno %s po dobropisech, vystavených faktur: %d.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = self::FACT.self::TELL;

    private const string TELL = ' Řekni to řemeslníkovi jednou větou; na nic se neptej, další faktura na zakázku je v pořádku.';

    /**
     * Věta o vyfakturovaném, nebo prázdný text. Doklad `$except` se nepočítá: obnovený tah po vystavení karty tak řekne
     * totéž, co původní tah.
     */
    public static function sentence(Job $job, ?string $except = null): string
    {
        $fact = self::fact($job, $except);

        return $fact === '' ? '' : $fact.self::TELL;
    }

    /** Kolik je na zakázce už vyfakturováno, bez pokynu, co s tím; prázdný text bez vystavené faktury. Doklad `$except` se nepočítá. */
    public static function fact(Job $job, ?string $except = null): string
    {
        $invoiced = self::amounts($job, $except);

        return $invoiced === null ? '' : sprintf(self::FACT, $job->title, $invoiced['after_credit_notes'], $invoiced['issued_invoices']);
    }

    /**
     * Tentýž fakt jako údaje, pro čtení zakázky; `null` bez vystavené faktury. Doklad `$except` se nepočítá.
     *
     * @return array{after_credit_notes: string, issued_invoices: int}|null
     */
    public static function amounts(Job $job, ?string $except = null): ?array
    {
        $invoices = array_values(array_filter(JobDocumentChoice::issued($job->id, InvoiceType::NAME), fn (Document $invoice) => $invoice->id !== $except));
        if ($invoices === []) {
            return null;
        }
        $payments = array_map(IssuedPayment::of(...), $invoices);
        try {
            $credited = InvoiceCredits::credited(array_map(fn (Document $invoice) => $invoice->id, $invoices));
            $net = ExactAmount::sum([...array_map(fn (IssuedPayment $payment) => $payment->payable, $payments), ...array_values($credited)]);
        } catch (Rejection) {
            // Součet mimo `bigint`: je to jen informace, tak se vynechá.
            return null;
        }

        return ['after_credit_notes' => SpokenAmount::of($net, $payments[0]->currency), 'issued_invoices' => count($invoices)];
    }
}
