<?php

namespace App\Domain\Crystallization\Corrections;

use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Ověření opravy ztuhlého slotu (ADR 0042, návrh §3.3): segment existuje, přišel až po
 * ztuhnutí a rozsah je uvnitř něj. Že je nová hodnota zároveň ve `changes`, hlídá stabilizátor.
 * Kontrola ověří jen citovaný rozsah, ne že jde opravdu o opravu (zbytkové riziko ADR 0042).
 */
final class CorrectionCheck
{
    /** Důvod zahození změny ztuhlého slotu, nebo `null`, když ji oprava dokládá. */
    public static function reason(Slot $frozen, ?SlotCorrection $correction, Transcript $transcript): ?DiscardReason
    {
        if ($correction === null) {
            return DiscardReason::FrozenWithoutCorrection;
        }

        $segment = $transcript->find($correction->segmentId);

        if ($segment === null) {
            return DiscardReason::UnknownSegment;
        }

        if ($frozen->frozenAfter === null || ! $transcript->cameAfter($segment->id, $frozen->frozenAfter)) {
            return DiscardReason::SegmentBeforeFreeze;
        }

        return $segment->contains($correction->from, $correction->to) ? null : DiscardReason::RangeOutsideSegment;
    }
}
