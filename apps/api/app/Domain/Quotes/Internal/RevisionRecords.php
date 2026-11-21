<?php

namespace App\Domain\Quotes\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventType;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Zápis kompletního snapshotu; volající drží zámek kořene agregátu. */
final class RevisionRecords
{
    /** @throws Rejection */
    public static function write(Quote $quote, QuoteContent $content, ?QuoteRevision $current = null): QuoteRevision
    {
        $totals = $content->totals();
        $revision = $current;
        if ($revision === null || $revision->sent_at !== null) {
            $revision = new QuoteRevision([
                'quote_id' => $quote->id,
                'revision_no' => ($current->revision_no ?? 0) + 1,
            ]);
        } else {
            DB::table('quote_lines')->where('revision_id', $revision->id)->delete();
        }
        $revision->fill([
            'price_basis' => $content->priceBasis,
            'currency' => 'CZK',
            'taxable_date' => $content->taxableDate,
            'valid_until' => $content->validUntil,
            'payment_method' => $content->paymentMethod->value,
            'totals' => $totals->toArray(),
        ])->save();

        foreach ($content->lines as $position => $line) {
            DB::table('quote_lines')->insert([
                'id' => (string) Str::uuid7(),
                'company_id' => $quote->company_id,
                'revision_id' => $revision->id,
                'position' => $position + 1,
                'name' => $line->name,
                'quantity' => $line->quantity,
                'unit' => $line->unit->value,
                'unit_price' => $line->unitPrice,
                'currency' => 'CZK',
                'vat_code' => $line->vatCode,
                'vat_mode' => $line->vatMode,
                'vat_rate_bp' => $totals->lines[$position]['vat_rate_bp'],
                'origin' => $line->origin,
            ]);
        }

        return $revision;
    }

    /**
     * @param  class-string<EventType>  $event
     * @return array{quote_id: string, revision_id: string, revision_no: int, version: int}
     */
    public static function recorded(ActionContext $context, Quote $quote, QuoteRevision $revision, string $event): array
    {
        $quote->save();
        AggregateVersion::advance($quote, $quote->version);
        $context->record($event, $quote->id, [
            'job_id' => $quote->job_id,
            'revision_id' => $revision->id,
            'revision_no' => $revision->revision_no,
        ]);

        return ['quote_id' => $quote->id, 'revision_id' => $revision->id, 'revision_no' => $revision->revision_no, 'version' => $quote->version];
    }
}
