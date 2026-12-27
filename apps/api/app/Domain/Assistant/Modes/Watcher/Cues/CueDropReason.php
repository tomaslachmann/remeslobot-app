<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

enum CueDropReason: string
{
    case ReducedMode = 'reduced_mode';
    case SubjectClosed = 'subject_closed';
    /** Porada bez sloučených podnětů, na kterou už je pozdě. */
    case BriefingMissed = 'briefing_missed';
    /** Pokus o kartu srážky, když karta už je nebo srážka skončila (#352, část 4c). */
    case CollisionSettled = 'collision_settled';
    /** Poslední pokus o kartu srážky, když karta pořád není: řemeslník dostane oznámení (#352, část 4c). */
    case CollisionUnresolved = 'collision_unresolved';
    /** Podnět dne návratu z nepřítomnosti, která byla ukončena nebo na kterou navazuje další (#1610). */
    case AbsenceNotEnding = 'absence_not_ending';
    /** Balík pro účetní už není co nabízet: odešel, měl kartu, nebo ho nahradil novější (#2442). */
    case PackSettled = 'pack_settled';
}
