<?php

namespace App\Domain\Quotes\Messages\FollowUp;

use Illuminate\Support\Str;

/**
 * Klíč idempotence připomenutí nabídky z myšlení ({@see QuoteFollowUpTemplate}, #56): klíč odvozený z klíče volání
 * s ID odeslané verze nabídky na konci, stejně jako zpráva k termínu (`AppointmentMessageKey`). Připomenutí může čekat
 * ve frontě (tiché hodiny) a přeověření před odesláním podle klíče najde verzi, o které mluví
 * (`QuoteStillAwaitingRecheck`). Totéž volání nad touž verzí dá vždy týž klíč; tvar klíče zná jen tahle třída.
 */
final class QuoteFollowUpKey
{
    private const string MARKER = ':quote_follow_up:';

    /** Klíč zprávy pod klíčem `$key` o odeslané verzi `$revisionId`. */
    public static function of(string $key, string $revisionId): string
    {
        return $key.self::MARKER.Str::lower($revisionId);
    }

    /** Odeslaná verze, o které zpráva mluví; `null`, když je klíč odjinud. */
    public static function revisionOf(string $key): ?string
    {
        if (! str_contains($key, self::MARKER)) {
            return null;
        }
        $id = Str::afterLast($key, self::MARKER);

        return Str::isUuid($id) ? $id : null;
    }
}
