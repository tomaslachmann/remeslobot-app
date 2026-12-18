<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/**
 * Druh návrhu, který o kartě řekne, jestli její znění složil kód z dat, ze kterých se po souhlasu jedná (#1717, review
 * #2125 S1): takové znění je opora částky v kontrole odpovědi ({@see ProposalWording::fromData()}). Znění, které napsala
 * Bára sama (otázka větou, oznámení), kontrolou peněz při vzniku neprošlo a oporou není. Druh, který rozhraní nemá,
 * znění z dat nemá (fail-closed).
 */
interface WordedFromData extends ProposalType
{
    public function wordedFromData(Proposal $proposal): bool;
}
