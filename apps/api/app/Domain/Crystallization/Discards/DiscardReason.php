<?php

namespace App\Domain\Crystallization\Discards;

/** Proč jádro položku z okna zahodilo; zapisuje se do tahu a měří v evalu. */
enum DiscardReason: string
{
    /**
     * Slot v řádku, jehož `row_id` blok před oknem neznal (i `row_id` přidělený až v tomtéž
     * okně), nebo v novém řádku s `tmp_id`, který okno nemá (ADR 0042, M2).
     */
    case UnknownRow = 'unknown_row';

    /** Slot v novém řádku s `tmp_id`, který okno dalo víc novým řádkům. */
    case DuplicateTmpId = 'duplicate_tmp_id';

    /** Zamčený slot kód nemění nikdy. */
    case Locked = 'locked';

    /** Model přepsal ztuhlý slot bez opravy slotu. */
    case FrozenWithoutCorrection = 'frozen_without_correction';

    /** Oprava odkazuje na segment, který v přepisu není. */
    case UnknownSegment = 'unknown_segment';

    /** Oprava odkazuje na segment, který přišel před ztuhnutím slotu nebo s ním. */
    case SegmentBeforeFreeze = 'segment_before_freeze';

    /** Rozsah opravy není uvnitř textu segmentu, nebo cituje jen bílé znaky. */
    case RangeOutsideSegment = 'range_outside_segment';

    /** Oprava bez změny téhož slotu ve stejném okně. */
    case CorrectionWithoutChange = 'correction_without_change';

    /** Okno uvádí tentýž slot víckrát v `zmeny`, `opravy` nebo `nejasne`. */
    case ConflictingEntries = 'conflicting_entries';

    /**
     * Položka `opravy`, která jmenuje dva sloty; oprava mění právě jeden slot a kód se po
     * domluvení zeptá (návrh §3.4).
     *
     * TODO(#267): převod schématu ji zahodí a vrátí vedle delty jako {@see DiscardedEntry}
     * s tímto důvodem, jednu na každý jmenovaný slot.
     */
    case CorrectionMultipleSlots = 'correction_multiple_slots';
}
