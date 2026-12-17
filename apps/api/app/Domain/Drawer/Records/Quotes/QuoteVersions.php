<?php

namespace App\Domain\Drawer\Records\Quotes;

use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;

/**
 * Verze nabídky v detailu (#1535): každá verze od první s číslem, částkou k úhradě ze snímku ve tvaru k vyslovení
 * ({@see QuoteRevision::spokenPayable()}), časem odeslání (`null` u konceptu) a příznakem, že ji zákazník přijal
 * (`accepted_revision_id` nabídky). Haléře ke kreslení jsou jen pro aplikaci ({@see AppOnly}). Nic se nepočítá znovu.
 */
final class QuoteVersions
{
    /** @return list<array<string, mixed>> */
    public static function of(Quote $quote, Timezone $timezone): array
    {
        return array_values(QuoteRevision::query()->where('quote_id', $quote->id)->orderBy('revision_no')->get()->map(function (QuoteRevision $revision) use ($quote, $timezone): array {
            $payable = $revision->totals['payable'] ?? null;

            return [
                'revision_no' => $revision->revision_no,
                'payable' => $revision->spokenPayable(),
                'sent_at' => $revision->sent_at === null ? null : IsoTimeRange::instantIn($revision->sent_at, $timezone),
                'accepted' => $quote->accepted_revision_id === $revision->id,
                'app' => new AppOnly(['payable_hellers' => is_int($payable) ? $payable : null, 'currency' => $revision->currency]),
            ];
        })->all());
    }
}
