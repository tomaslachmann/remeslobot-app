<?php

namespace App\Domain\Assistant\Internal;

/**
 * Stav tahu (`assistant_turns.state`, CHECK). Běžící tah je i ten, jehož worker spadl: další
 * job pro subjekt ho obnoví od posledního uloženého kroku. `cancelled` zatím nikdo nenastavuje.
 */
enum TurnState: string
{
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
