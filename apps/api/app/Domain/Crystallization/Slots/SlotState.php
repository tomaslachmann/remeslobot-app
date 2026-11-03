<?php

namespace App\Domain\Crystallization\Slots;

/** Stav slotu (`CONTEXT.md`, ADR 0042). */
enum SlotState: string
{
    /** Nic neřečeno; neztuhne nikdy. */
    case Empty = 'empty';

    /** Hodnota je, ale ještě se může změnit. */
    case Candidate = 'candidate';

    /** Přežil další okno beze změny; mění ho jen oprava slotu. */
    case Frozen = 'frozen';

    /** Parťák se po domluvení zeptá. */
    case Unclear = 'unclear';

    /** Řemeslník na slot ťukl; kód ho nezmění. */
    case Locked = 'locked';
}
