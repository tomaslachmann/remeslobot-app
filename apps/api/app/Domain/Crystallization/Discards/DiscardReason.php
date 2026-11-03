<?php

namespace App\Domain\Crystallization\Discards;

/** Proč stabilizátor položku z okna zahodil; zapisuje se do tahu a měří v evalu. */
enum DiscardReason: string
{
    /** Zamčený slot kód nemění nikdy. */
    case Locked = 'locked';

    /** Model přepsal ztuhlý slot bez opravy slotu. */
    case FrozenWithoutCorrection = 'frozen_without_correction';

    /** Oprava odkazuje na segment, který v přepisu není. */
    case UnknownSegment = 'unknown_segment';

    /** Oprava odkazuje na segment, který přišel před ztuhnutím slotu nebo s ním. */
    case SegmentBeforeFreeze = 'segment_before_freeze';

    /** Rozsah opravy není uvnitř segmentu, nebo cituje jen mezery. */
    case RangeOutsideSegment = 'range_outside_segment';

    /** Oprava bez změny téhož slotu ve stejném okně. */
    case CorrectionWithoutChange = 'correction_without_change';

    /** Okno uvádí tentýž slot víckrát v `zmeny`, `opravy` nebo `nejasne`. */
    case ConflictingEntries = 'conflicting_entries';
}
