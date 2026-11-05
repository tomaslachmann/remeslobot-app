<?php

namespace App\Domain\Dictation;

use DateTimeInterface;

/**
 * Živost diktátu (ADR 0042, návrh §3.1): nejvýš 40 oken zpracovaných modelem a 3 minuty od
 * začátku. Po vyčerpání živost končí: další okna jen doplní segmenty a blok dokončí finální
 * průchod po domluvení.
 */
final class DictationLimits
{
    public const int MAX_WINDOWS = 40;

    public const int MAX_SECONDS = 180;

    /**
     * Zpracuje model okno, které přišlo v `$at`, ještě živě?
     *
     * TODO(#234): nad měkkým rozpočtem firmy (ADR 0042, Degradace) živost končí taky.
     */
    public static function live(Dictation $dictation, DateTimeInterface $at): bool
    {
        return ! $dictation->finished()
            && $dictation->live_windows < self::MAX_WINDOWS
            && $at->getTimestamp() - $dictation->started_at->getTimestamp() < self::MAX_SECONDS;
    }
}
