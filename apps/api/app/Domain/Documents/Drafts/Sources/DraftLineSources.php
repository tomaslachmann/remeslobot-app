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
 * náklad firmy u téže zakázky jako koncept (koncept bez zakázky jen na režii), který není zrušený, a položka účtenky
 * (nebo celý náklad) není v jiném konceptu ani na vystaveném dokladu ({@see BilledCosts}, po položkách, #1465); položka
 * účtenky musí patřit k témuž nákladu a v seznamu být jednou. Ověřuje se
 * v úpravě konceptu ({@see ReviseInvoiceDraft}) pod zámkem konceptu i nákladů, takže souběžná úprava jiného konceptu
 * ani zrušení nákladu (`CancelCost`) mezi kontrolou a zápisem neprojde. Firmu hlídá RLS: cizí náklad je neznámý.
 *
 * Kód nic nepočítá: zdroj je jen vazba, cenu položky určuje její původ (ceník, nebo řečená cena). Zdroj položky, která
 * v konceptu už je, převezme úprava z uložené položky ({@see KeptSources}), ne z toho, co poslal volající.
 */
final class DraftLineSources
{
    /** Položka účtenky je přeúčtovaná jinde (#1465), s místem z {@see BilledCosts::place()}. TODO(#746): text pro model bez evalu. */
    public const string RECEIPT_LINE_BILLED = 'Tahle položka účtenky už je přeúčtovaná %s; podruhé ji fakturovat nejde.';

    /** Z nákladu je něco přeúčtované jinde a položka bere celý náklad. TODO(#746): text pro model bez evalu. */
    public const string COST_BILLED = 'Z nákladu, ze kterého položka je, už je něco přeúčtované %s; celý náklad podruhé fakturovat nejde.';

    /**
     * @param  list<DraftLine>  $lines  úplný seznam položek konceptu `$draft`
     *
     * @throws Rejection `invalid_line_source`, `unknown_cost`, `cost_other_job`, `cost_cancelled`, `cost_already_billed`
     *                   s pořadím položky (`line`, od 1)
     */
    public static function assert(Document $draft, array $lines): void
    {
        $sourced = array_filter($lines, fn (DraftLine $line) => $line->sourced());
        if ($sourced === []) {
            return;
        }
        $costs = self::lockedCosts($sourced);
        $seen = [];
        foreach ($sourced as $index => $line) {
            $fail = fn (string $code, string $reason) => new Rejection($code, $reason, ['line' => $index + 1]);
            $costId = strtolower((string) $line->sourceCostId);
            $cost = $costs[$costId] ?? throw $fail('unknown_cost', 'Náklad, ze kterého položka je, ve firmě není.');
            // Náklad bez položky účtenky (třeba z věty) smí být rozepsaný do víc položek; položka účtenky jen jednou.
            $receiptLine = strtolower((string) $line->sourceReceiptLineId);
            if ($receiptLine !== '' && isset($seen[$receiptLine])) {
                throw $fail('invalid_line_source', 'Táž položka z účtenky je v konceptu dvakrát.');
            }
            $seen[$receiptLine] = true;
            if ($cost->cancelled_at !== null) {
                throw $fail('cost_cancelled', 'Náklad, ze kterého položka je, je zrušený.');
            }
            if (strtolower((string) $cost->job_id) !== strtolower((string) $draft->job_id)) {
                throw $fail('cost_other_job', 'Náklad, ze kterého položka je, není u téže zakázky jako faktura.');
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
     * Položka účtenky smí být přeúčtovaná jen jednou a celý náklad (bez položky účtenky) jen tam, kde žádná jeho položka
     * jinde není ({@see BilledCosts}, zakladatel 20. 12. 2026: „Ano, po položkách (Doporučeno)“). Výsledek řekne, kde
     * položka už je, ať to Bára řekne řemeslníkovi.
     *
     * @param  list<string>  $costIds
     * @param  list<DraftLine>  $lines
     *
     * @throws Rejection `cost_already_billed` s dokladem (`document_id`) a tím, jestli je vystavený (`issued`)
     */
    private static function assertNotBilledElsewhere(Document $draft, array $costIds, array $lines): void
    {
        $billed = BilledCosts::lines($costIds, $draft->id);
        foreach ($lines as $index => $line) {
            foreach ($line->sourced() ? $billed : [] as $other) {
                if (BilledCosts::clashes((string) $line->sourceCostId, $line->sourceReceiptLineId, $other)) {
                    throw new Rejection('cost_already_billed', sprintf($line->sourceReceiptLineId === null ? self::COST_BILLED : self::RECEIPT_LINE_BILLED, BilledCosts::place($other)), [
                        'document_id' => $other['document_id'], 'issued' => $other['issued'], 'line' => $index + 1,
                    ]);
                }
            }
        }
    }
}
