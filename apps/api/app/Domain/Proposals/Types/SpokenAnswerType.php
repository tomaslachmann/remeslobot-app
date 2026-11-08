<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/** Druh návrhu, jehož odpověď může být řemeslníkova zpráva parťákovi v rozhovoru (#703). */
interface SpokenAnswerType extends ProposalType
{
    /** Co řemeslník odpovědí řekl, jako by to napsal; `null` = odpověď zprávou není. */
    public function spokenAnswer(Proposal $proposal): ?string;
}
