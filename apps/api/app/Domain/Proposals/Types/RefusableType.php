<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Commands\UndoesOnRefusal;
use App\Domain\Proposals\Proposal;

/**
 * Druh návrhu, který čeká na souhlas s příkazem: když řemeslník řekne ne, příkaz smí vrátit, co kvůli němu vzniklo
 * ({@see UndoesOnRefusal}). Vykonavatel se podle druhu nevětví, zeptá se modulu.
 */
interface RefusableType extends ProposalType
{
    /** Příkaz, který odmítnutím neproběhl; `null`, když ho dnešní tvar obsahu nepřečte. */
    public function refusedCall(Proposal $proposal): ?CommandCall;
}
