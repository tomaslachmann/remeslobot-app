<?php

namespace App\Domain\Assistant\Internal;

/**
 * Stav tahu (`assistant_turns.state`, CHECK). Běžící tah je i ten, jehož worker spadl: další
 * job pro subjekt ho obnoví od posledního uloženého kroku. `cancelled` je tah, jehož vstup
 * řemeslník zrušil ({@see TurnStop}).
 */
enum TurnState: string
{
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
