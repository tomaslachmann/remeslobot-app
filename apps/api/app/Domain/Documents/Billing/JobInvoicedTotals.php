<?php

namespace App\Domain\Documents\Billing;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\ExactAmount;
use LogicException;

/**
 * Vyfakturováno u zakázky (#1467): součet vystavených dokladů zakázky ze zapečetěných součtů dokladů, nic se
 * nepřepočítává (ADR 0039). Doklady čte {@see DocumentBilling::issuedForJobs()}, takže koncept se nepočítá a dobropis
 * (záporný) částku snižuje. Zálohy se zvlášť nepřičítají (rozhodnutí orchestrátora v #1467: zakázka se tak při záloze
 * a následné faktuře nezapočte dvakrát). Doklady jsou jen v CZK. Volá se v kontextu firmy dokladů.
 */
final class JobInvoicedTotals
{
    /**
     * Součet základů bez DPH (`$withoutVat`), jinak celkových částek s DPH, a počet vystavených dokladů zakázky.
     *
     * @return array{amount: int, documents: int}
     *
     * @throws Rejection když se součet nevejde do `bigint`
     */
    public static function of(string $jobId, bool $withoutVat): array
    {
        $key = $withoutVat ? 'base' : 'total';
        $documents = DocumentBilling::issuedForJobs([$jobId]);

        return [
            'amount' => ExactAmount::sum(array_map(fn (Document $document): int => is_int($document->totals[$key] ?? null)
                ? $document->totals[$key] : throw new LogicException("Vystavený doklad nemá zapečetěnou částku `{$key}`."), $documents)),
            'documents' => count($documents),
        ];
    }
}
