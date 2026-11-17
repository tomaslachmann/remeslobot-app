<?php

namespace App\Domain\Dictation;

use App\Domain\SpendingCap\Degradations\Degradations;
use App\Domain\SpendingCap\Degradations\LiveDictation\LiveDictationDegradation;
use DateTimeInterface;

/**
 * Živost diktátu (ADR 0042, návrh §3.1): nejvýš 40 oken zpracovaných modelem, 3 minuty od
 * začátku a jen pod měkkým stropem útraty firmy (ADR 0042, Degradace; {@see LiveDictationDegradation}).
 * Po vyčerpání živost končí: další okna jen doplní segmenty a blok dokončí finální průchod po
 * domluvení.
 */
final readonly class DictationLimits
{
    public const int MAX_WINDOWS = 40;

    public const int MAX_SECONDS = 180;

    public function __construct(private Degradations $degradations) {}

    /** Zpracuje model okno, které přišlo v `$at`, ještě živě? Strop útraty čte až po levných mezích. */
    public function live(Dictation $dictation, DateTimeInterface $at): bool
    {
        return ! $dictation->finished()
            && $dictation->live_windows < self::MAX_WINDOWS
            && $at->getTimestamp() - $dictation->started_at->getTimestamp() < self::MAX_SECONDS
            && $this->degradations->runs(LiveDictationDegradation::NAME, $dictation->company_id);
    }
}
