<?php

namespace App\Domain\Documents\CreditNotes;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\ExactAmount;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Dobropisy vystavené k faktuře (#54). Faktura je neměnná (ADR 0003): co z ní dobropisy opravily, se čte ze
 * zapečetěných dobropisů a jejich položek, které odkazují na položky faktury (`corrected_line_id`).
 *
 * Co zbývá zaplatit (platby a dobropisy dohromady) a stav úhrady počítá `DocumentBilling`; odtud bere jen součty
 * dobropisů faktur ({@see self::credited()}).
 */
final class InvoiceCredits
{
    public const string LOCK = 'invoice_credits';

    /**
     * Vystavení dobropisů téže faktury jdou za sebou do konce transakce, takže každé vidí položky předchozích
     * a strop položky nemůže projít dvakrát souběžně.
     */
    public static function lock(Document $invoice): void
    {
        TransactionLock::acquire(self::LOCK, $invoice->id);
    }

    /**
     * Součty částek k úhradě vystavených dobropisů faktur jedním dotazem (záporné). Faktura bez dobropisu chybí.
     *
     * @param  list<string>  $invoiceIds
     * @return array<string, int> ID faktury => součet jejích dobropisů
     *
     * @throws Rejection když se součet nevejde do `bigint`
     * @throws LogicException když vystavený dobropis nemá částku k úhradě
     */
    public static function credited(array $invoiceIds): array
    {
        $amounts = [];
        $credits = Document::query()->whereIn('original_document_id', $invoiceIds)->where('state', Document::ISSUED)->get(['original_document_id', 'totals']);
        foreach ($credits as $credit) {
            $payable = $credit->totals['payable'] ?? null;
            $amounts[(string) $credit->original_document_id][] = is_int($payable) ? $payable : throw new LogicException('Vystavený dobropis nemá částku k úhradě.');
        }

        return array_map(fn (array $list): int => ExactAmount::sum($list), $amounts);
    }

    /**
     * Položky vystavených dobropisů faktury v pořadí vystavení, každá s položkou faktury, kterou opravuje.
     *
     * @return list<array{corrected_line_id: string, quantity: numeric-string, unit: string, unit_price: int}>
     */
    public static function lines(Document $invoice): array
    {
        /** @var list<array{corrected_line_id: string, quantity: numeric-string, unit: string, unit_price: int}> $lines */
        $lines = DB::table('document_lines')->join('documents', 'documents.id', '=', 'document_lines.document_id')
            ->where('documents.original_document_id', $invoice->id)->where('documents.state', Document::ISSUED)
            ->orderBy('documents.seal_no')->orderBy('document_lines.position')
            ->get(['document_lines.corrected_line_id', 'document_lines.quantity', 'document_lines.unit', 'document_lines.unit_price'])
            ->map(fn (object $line) => (array) $line)->values()->all();

        return $lines;
    }
}
