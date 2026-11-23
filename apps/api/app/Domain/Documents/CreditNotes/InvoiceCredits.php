<?php

namespace App\Domain\Documents\CreditNotes;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\ExactAmount;
use App\Support\Database\TransactionLock;
use LogicException;

/**
 * Dobropisy vystavené k faktuře (#54). Faktura je neměnná (ADR 0003), takže co po opravách zbývá zaplatit, se
 * počítá ze zapečetěných součtů faktury a jejích dobropisů, ne úpravou faktury.
 *
 * Součet dobropisů nesmí překročit fakturu v žádném řádku rekapitulace DPH (režim, kód a sazba): dobropis nesmí
 * vrátit víc základu ani daně, než faktura v té sazbě vybrala, a tím ani víc než celou fakturu.
 *
 * TODO(#52): stav úhrady (platby a jejich přiřazení k dokladům) řeší #52; tady je jen částka z dokladů.
 */
final class InvoiceCredits
{
    private const string LOCK = 'invoice_credits';

    /**
     * Vystavení dobropisů téže faktury jdou za sebou do konce transakce, takže každé vidí dobropisy předchozích
     * a kontrola překročení nemůže projít dvakrát souběžně.
     */
    public static function lock(Document $invoice): void
    {
        TransactionLock::acquire(self::LOCK, $invoice->id);
    }

    /**
     * @throws Rejection `credit_exceeds_invoice`, když by dobropis `$credit` se dřívějšími dobropisy vrátil v některé
     *                   sazbě víc, než faktura účtovala
     */
    public static function assertWithin(Document $invoice, ComputedTotals $credit): void
    {
        $remaining = self::groups([self::totals($invoice)]);
        foreach (self::groups([...self::issued($invoice), $credit->toArray()]) as $key => $credited) {
            $left = $remaining[$key] ?? ['base' => 0, 'vat' => 0, 'total' => 0];
            foreach (['base', 'vat', 'total'] as $amount) {
                if (ExactAmount::sum([$left[$amount], $credited[$amount]]) < 0) {
                    throw new Rejection('credit_exceeds_invoice', 'Dobropis by spolu s dřívějšími vrátil víc, než faktura účtovala.');
                }
            }
        }
    }

    /**
     * Co zbývá zaplatit podle dokladů: částka k úhradě faktury plus částky k úhradě jejích dobropisů (záporné).
     *
     * @throws Rejection když se součet nevejde do `bigint`
     * @throws LogicException když vystavený doklad nemá částku k úhradě
     */
    public static function payable(Document $invoice): int
    {
        return ExactAmount::sum(array_map(fn (array $totals) => is_int($totals['payable'] ?? null) ? $totals['payable'] : throw new LogicException('Vystavený doklad nemá částku k úhradě.'), [self::totals($invoice), ...self::issued($invoice)]));
    }

    /**
     * Zapečetěné součty vystavených dobropisů faktury.
     *
     * @return list<array<string, mixed>>
     */
    private static function issued(Document $invoice): array
    {
        return array_values(Document::query()->where('original_document_id', $invoice->id)->where('state', Document::ISSUED)->orderBy('id')
            ->get()->map(fn (Document $credit) => self::totals($credit))->all());
    }

    /** @return array<string, mixed> */
    private static function totals(Document $document): array
    {
        return $document->totals ?? [];
    }

    /**
     * Součty dokladů po řádcích rekapitulace DPH.
     *
     * @param  list<array<string, mixed>>  $documents  součty ve tvaru `ComputedTotals::toArray()`
     * @return array<string, array{base: int, vat: int, total: int}>
     *
     * @throws Rejection když se součet nevejde do `bigint`
     */
    private static function groups(array $documents): array
    {
        $groups = [];
        foreach ($documents as $totals) {
            /** @var list<array{vat_mode: string, vat_code: string|null, vat_rate_bp: int, base: int, vat: int, total: int}> $recap */
            $recap = $totals['recap'] ?? [];
            foreach ($recap as $row) {
                $key = "{$row['vat_mode']}|{$row['vat_code']}|{$row['vat_rate_bp']}";
                $groups[$key] ??= ['base' => 0, 'vat' => 0, 'total' => 0];
                $groups[$key] = array_map(fn (string $amount) => ExactAmount::sum([$groups[$key][$amount], $row[$amount]]), ['base' => 'base', 'vat' => 'vat', 'total' => 'total']);
            }
        }

        return $groups;
    }
}
