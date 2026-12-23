<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/**
 * Druh návrhu, jehož (některé) karty zakládá kód mimo tah Báry, takže o nich řemeslník z rozhovoru neví, i když v něm
 * karta stojí (#238: napsal někdo z jeho kontaktů). Oznámení na telefon se podle toho řídí.
 */
interface RaisedOutsideTurnType extends ProposalType
{
    /** Vznikla tahle karta mimo tah? */
    public function raisedOutsideTurn(Proposal $proposal): bool;
}
