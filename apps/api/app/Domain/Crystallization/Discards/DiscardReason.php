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

    /**
     * Slot, který druh věty z okna nemá (ani jako pole řádku), i nový řádek u druhu věty bez
     * řádků (klíč `new_rows[<tmp_id>].<pole>`).
     */
    case UnknownSlot = 'unknown_slot';

    /** Hodnota druhu, který slot nebere (číslo v `who`, cena v množství…). */
    case WrongValueKind = 'wrong_value_kind';

    /** Hodnota, kterou její druh neuzná (prázdné id, prázdný text, jednotka mimo seznam); zahodí ji převod výstupu. */
    case InvalidValue = 'invalid_value';

    /**
     * Hodnota odkazuje na id (člověk, položka ceníku), které okno modelu v kontextu firmy
     * neposlalo; zahodí ji okno diktátu, převod výstupu kontext nezná.
     */
    case UnknownReference = 'unknown_reference';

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

    /** Okno uvádí tentýž slot víckrát v `changes`, `corrections` nebo `questions`. */
    case ConflictingEntries = 'conflicting_entries';

    /**
     * Položka `corrections`, která jmenuje dva sloty; oprava mění právě jeden slot a kód se po
     * domluvení zeptá (návrh §3.4). Zahodí ji převod výstupu, jednu na každý jmenovaný slot.
     */
    case CorrectionMultipleSlots = 'correction_multiple_slots';
}
