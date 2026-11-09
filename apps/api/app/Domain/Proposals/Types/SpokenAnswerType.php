<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/** Druh návrhu, jehož odpověď může být řemeslníkova zpráva parťákovi v rozhovoru (#703). */
interface SpokenAnswerType extends ProposalType
{
    /** Na co se parťák řemeslníka zeptal, jeho slovy; `null` = znění nemá. */
    public function spokenQuestion(Proposal $proposal): ?string;

    /** Co řemeslník odpovědí řekl, jako by to napsal; `null` = odpověď zprávou není. */
    public function spokenAnswer(Proposal $proposal): ?string;

    /**
     * Co Bára řekne vlastníkovi rozhovoru, když návrh vyřídil někdo jiný (#777): kdo, čeho se to týká
     * a při selhání, co se nepovedlo. `$colleague` stojí uvnitř věty v 1. pádě. `null` = takový výsledek
     * tenhle druh nemá; selhání větu mít musí.
     */
    public function colleagueNotice(Proposal $proposal, string $colleague): ?string;
}
