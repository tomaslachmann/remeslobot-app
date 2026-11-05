<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

/**
 * Stav podnětu (CONTEXT: Podnět, ADR 0044). Stejné hodnoty hlídá CHECK `assistant_cues_status_check`.
 */
enum CueStatus: string
{
    /** Čeká, až ho vezme myslící tah. */
    case Pending = 'pending';
    /** Sloučený do porady (`merged_into`). */
    case Merged = 'merged';
    /** Vzal ho myslící tah (`turn_id`). */
    case Thought = 'thought';
    /** Zahozený s důvodem (`drop_reason`). */
    case Dropped = 'dropped';
}
