<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/** Druh návrhu, jehož odpověď může Bára předat zákazníkovi, kvůli kterému návrh vznikl (#810). */
interface RelayedAnswerType extends ProposalType
{
    /** Má se uložená odpověď předat zákazníkovi? Kdo smí a kam, řeší navazující tah. */
    public function relaysAnswer(Proposal $proposal): bool;
}
