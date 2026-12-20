<?php

namespace App\Domain\Documents\Drafts\Sources;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zdroje položek konceptu faktury (#1464, CONTEXT: Náklad, Účtenka, Koncept): přeúčtovaná položka smí odkazovat jen na
 * náklad firmy u téže zakázky jako koncept (koncept bez zakázky jen na režii), který není zrušený a není v jiném
 * konceptu ani na vystaveném dokladu; položka účtenky musí patřit k témuž nákladu a v seznamu být jednou. Ověřuje se
 * v úpravě konceptu ({@see ReviseInvoiceDraft}) pod zámkem konceptu i nákladů, takže souběžná úprava jiného konceptu
 * ani zrušení nákladu (`CancelCost`) mezi kontrolou a zápisem neprojde. Firmu hlídá RLS: cizí náklad je neznámý.
 *
 * Kód nic nepáruje ani nepočítá: zdroj je jen vazba, cenu položky určuje její původ (ceník, nebo řečená cena).
 */
final class DraftLineSources
{
    /**
     * @param  list<DraftLine>  $lines  úplný seznam položek konceptu `$draft`
     *
     * @throws Rejection `invalid_line_source`, `unknown_cost`, `cost_other_job`, `cost_cancelled`, `cost_already_billed`
     *                   s pořadím položky (`line`, od 1)
     */
    public static function assert(Document $draft, array $lines): void
    {
        $sourced = array_filter($lines, fn (DraftLine $line) => $line->sourceCostId !== null || $line->sourceReceiptLineId !== null);
        if ($sourced === []) {
            return;
        }
        $costs = self::lockedCosts($sourced);
        $seen = [];
        foreach ($sourced as $index => $line) {
            $fail = fn (string $code, string $reason) => new Rejection($code, $reason, ['line' => $index + 1]);
            $costId = strtolower((string) $line->sourceCostId);
            $cost = $costs[$costId] ?? throw $fail('unknown_cost', 'Náklad, ze kterého položka je, ve firmě není.');
            $key = $costId.':'.strtolower((string) $line->sourceReceiptLineId);
            if (isset($seen[$key])) {
                throw $fail('invalid_line_source', 'Táž položka z účtenky je v konceptu dvakrát.');
            }
            $seen[$key] = true;
            if ($cost->cancelled_at !== null) {
                throw $fail('cost_cancelled', 'Náklad, ze kterého položka je, je zrušený.');
            }
            if (strtolower((string) $cost->job_id) !== strtolower((string) $draft->job_id)) {
                throw $fail('cost_other_job', 'Náklad, ze kterého položka je, patří k jiné zakázce než faktura.');
            }
            if ($line->sourceReceiptLineId !== null && ! self::receiptLineOf($costId, $line->sourceReceiptLineId)) {
                throw $fail('invalid_line_source', 'Položka účtenky k tomuto nákladu nepatří.');
            }
        }
        self::assertNotBilledElsewhere($draft, array_keys($costs), $lines);
    }

    /**
     * Náklady položek uzamčené v pořadí ID (souběžné úpravy zamykají stejně), podle ID malými písmeny. Položka účtenky
     * bez nákladu a hodnota, která není UUID, se odmítnou hned.
     *
     * @param  array<int, DraftLine>  $sourced
     * @return array<string, object{id: string, job_id: ?string, cancelled_at: ?string}>
     *
     * @throws Rejection `invalid_line_source`
     */
    private static function lockedCosts(array $sourced): array
    {
        foreach ($sourced as $index => $line) {
            if ($line->sourceCostId === null || ! Str::isUuid($line->sourceCostId) || ($line->sourceReceiptLineId !== null && ! Str::isUuid($line->sourceReceiptLineId))) {
                throw new Rejection('invalid_line_source', 'Položka z účtenky potřebuje náklad a položku účtenky z výsledku nástroje.', ['line' => $index + 1]);
            }
        }
        $ids = array_values(array_unique(array_map(fn (DraftLine $line) => strtolower((string) $line->sourceCostId), $sourced)));
        /** @var array<string, object{id: string, job_id: ?string, cancelled_at: ?string}> $costs */
        $costs = DB::table('costs')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'job_id', 'cancelled_at'])
            ->keyBy(fn (object $cost) => is_string($cost->id) ? strtolower($cost->id) : '')->all();

        return $costs;
    }

    private static function receiptLineOf(string $costId, string $receiptLineId): bool
    {
        return DB::table('cost_receipt_lines')->where('cost_id', $costId)->where('id', $receiptLineId)->exists();
    }

    /**
     * Náklad smí být přeúčtovaný jen jednou: ne v jiném konceptu ani na vystaveném dokladu (i dřívějším, ne jen faktuře).
     *
     * @param  list<string>  $costIds
     * @param  list<DraftLine>  $lines
     *
     * @throws Rejection `cost_already_billed` s dokladem (`document_id`) a tím, jestli je vystavený (`issued`)
     */
    private static function assertNotBilledElsewhere(Document $draft, array $costIds, array $lines): void
    {
        $billed = DB::table('document_lines')->join('documents', 'documents.id', '=', 'document_lines.document_id')
            ->whereIn('document_lines.source_cost_id', $costIds)->where('document_lines.document_id', '<>', $draft->id)
            ->orderBy('documents.id')->first(['document_lines.source_cost_id', 'documents.id', 'documents.state']);
        if ($billed === null) {
            return;
        }
        $issued = $billed->state !== Document::DRAFT;
        $costId = is_string($billed->source_cost_id) ? strtolower($billed->source_cost_id) : '';
        $index = array_key_first(array_filter($lines, fn (DraftLine $line) => strtolower((string) $line->sourceCostId) === $costId));
        throw new Rejection('cost_already_billed', $issued ? 'Náklad, ze kterého položka je, už je na vystaveném dokladu.' : 'Náklad, ze kterého položka je, už je v jiném konceptu.', [
            'document_id' => $billed->id, 'issued' => $issued, 'line' => ((int) $index) + 1,
        ]);
    }
}
