<?php

namespace App\Domain\Documents\Drafts\Sources;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use Illuminate\Support\Facades\DB;

/**
 * Jedno pravidlo „náklad je přeúčtovaný“ (#1464, review #2154 S3; #1465): náklad je zdrojem položky dokladu, konceptu
 * i vystaveného. Položku vystavené faktury, kterou dobropisy celou odečetly (částka položky po dobropisech je nula),
 * pravidlo nepočítá: dobropis náklad uvolní (zakladatel 20. 12. 2026: „Ano, dobropis náklad uvolní (Doporučeno)“).
 * Částečný dobropis (sleva, menší množství) položku nechá přeúčtovanou. Čte ho úprava konceptu
 * ({@see DraftLineSources}), zrušení nákladu (`CancelCost`), jeho přeřazení k jiné zakázce (`CorrectCost`) i čtení
 * nákladu pro Báru; zápisy drží zámek řádku nákladu, takže souběžný zápis zdroje mezi kontrolou a změnou neprojde.
 *
 * Po položkách (zakladatel 20. 12. 2026: „Ano, po položkách (Doporučeno)“): různé položky téže účtenky smí být na
 * různých dokladech, táž položka jen jednou ({@see self::clashes()}); náklad přeúčtovaný celý (bez položky účtenky)
 * drží celý náklad.
 *
 * @phpstan-type Billed array{cost_id: string, receipt_line_id: string|null, document_id: string, issued: bool}
 */
final class BilledCosts
{
    /** Kód odmítnutí změny přeúčtovaného nákladu (zrušení, přeřazení). */
    public const string REJECTION = 'cost_billed';

    /** Kde je přeúčtovaný: v konceptu. TODO(#746): text pro model bez evalu. */
    public const string IN_DRAFT = 'v konceptu faktury';

    /** Kde je přeúčtovaný: na vystavené faktuře s číslem. TODO(#746): text pro model bez evalu. */
    public const string ON_INVOICE = 'na faktuře %s';

    /** Kde je přeúčtovaný: na vystaveném dokladu bez čísla řady. TODO(#746): text pro model bez evalu. */
    public const string ON_ISSUED = 'na vystavené faktuře';

    /**
     * Přeúčtované položky nákladů `$costIds` mimo doklad `$except`, podle ID dokladu a pořadí položky.
     *
     * @param  list<string>  $costIds
     * @return list<Billed>
     */
    public static function lines(array $costIds, ?string $except = null): array
    {
        if ($costIds === []) {
            return [];
        }
        $rows = array_map(fn (object $row): array => [
            'cost_id' => strtolower(self::text($row->source_cost_id)),
            'receipt_line_id' => is_string($row->source_receipt_line_id) ? strtolower($row->source_receipt_line_id) : null,
            'document_id' => self::text($row->id),
            'issued' => $row->state !== Document::DRAFT,
            'position' => is_numeric($row->position) ? (int) $row->position : 0,
        ], DB::table('document_lines')->join('documents', 'documents.id', '=', 'document_lines.document_id')
            ->whereIn('document_lines.source_cost_id', $costIds)
            ->when($except !== null, fn ($query) => $query->where('document_lines.document_id', '<>', $except))
            ->orderBy('documents.id')->orderBy('document_lines.position')
            ->get(['document_lines.source_cost_id', 'document_lines.source_receipt_line_id', 'document_lines.position', 'documents.id', 'documents.state'])->all());
        $released = self::released(array_values(array_unique(array_column(array_filter($rows, fn (array $row) => $row['issued']), 'document_id'))));

        return array_values(array_map(
            fn (array $row): array => ['cost_id' => $row['cost_id'], 'receipt_line_id' => $row['receipt_line_id'], 'document_id' => $row['document_id'], 'issued' => $row['issued']],
            array_filter($rows, fn (array $row) => ! isset($released[$row['document_id']][$row['position']])),
        ));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Sráží se zdroj (náklad `$costId`, položka účtenky `$receiptLineId`) s přeúčtovanou položkou `$billed`: týž náklad
     * a buď táž položka účtenky, nebo jedna z nich je celý náklad bez položky.
     *
     * @param  Billed  $billed
     */
    public static function clashes(string $costId, ?string $receiptLineId, array $billed): bool
    {
        return strtolower($costId) === $billed['cost_id']
            && ($receiptLineId === null || $billed['receipt_line_id'] === null || strtolower($receiptLineId) === $billed['receipt_line_id']);
    }

    /**
     * Lidsky, kde je položka přeúčtovaná: „v konceptu faktury“, nebo „na faktuře 2026-0012“.
     *
     * @param  Billed  $billed
     */
    public static function place(array $billed): string
    {
        if (! $billed['issued']) {
            return self::IN_DRAFT;
        }
        $number = IssuedPayment::numberOf(Document::query()->findOrFail($billed['document_id']));

        return $number === null ? self::ON_ISSUED : sprintf(self::ON_INVOICE, $number);
    }

    /**
     * Odmítne změnu přeúčtovaného nákladu `$costId` větou `$onIssued` (je na vystaveném dokladu), nebo `$inDraft`
     * (je v konceptu).
     *
     * @throws Rejection {@see self::REJECTION} s dokladem (`document_id`) a tím, jestli je vystavený (`issued`)
     */
    public static function refuse(string $costId, string $onIssued, string $inDraft): void
    {
        $billed = self::lines([$costId])[0] ?? null;
        if ($billed !== null) {
            throw new Rejection(self::REJECTION, $billed['issued'] ? $onIssued : $inDraft, ['document_id' => $billed['document_id'], 'issued' => $billed['issued']]);
        }
    }

    /**
     * Položky vystavených faktur `$invoiceIds`, které vystavené dobropisy odečetly celé (částka po dobropisech je nula,
     * na faktuře nenulová),
     * z téhož stavu, ze kterého dobropis hlídá strop položky ({@see CreditNoteContent::remaining()}).
     *
     * @param  list<string>  $invoiceIds
     * @return array<string, array<int, true>> ID faktury => pořadí položky
     *                                         Fakturu, jejíž zbytek nejde spočítat (částka mimo `bigint`), neuvolní: položka zůstane přeúčtovaná.
     */
    private static function released(array $invoiceIds): array
    {
        $credited = $invoiceIds === [] ? [] : Document::query()->whereIn('original_document_id', $invoiceIds)->where('state', Document::ISSUED)->distinct()->pluck('original_document_id')->all();
        $released = [];
        foreach (Document::query()->whereKey($credited)->get() as $invoice) {
            try {
                // Jen položka, která na faktuře něco stála: položku za 0 Kč dobropis jiné položky neuvolní (review #2162 L1).
                $priced = array_flip(DB::table('document_lines')->where('document_id', $invoice->id)->where('unit_price', '<>', 0)->where('quantity', '<>', 0)->pluck('position')->map(fn (mixed $position) => is_numeric($position) ? (int) $position : -1)->all());
                $released[$invoice->id] = array_map(fn () => true, array_filter(CreditNoteContent::remaining($invoice), fn (array $line, int $position) => $line['amount'] === 0 && isset($priced[$position]), ARRAY_FILTER_USE_BOTH));
            } catch (Rejection) {
                continue;
            }
        }

        return $released;
    }
}
