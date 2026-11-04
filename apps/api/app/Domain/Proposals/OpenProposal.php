<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Types\AnswerOptions;

/**
 * Návrh, který čeká na rozhodnutí řemeslníka, s odpověďmi, které jeho druh nabízí (výpis pro
 * aplikaci, #170).
 */
final readonly class OpenProposal
{
    public function __construct(
        public Proposal $proposal,
        public AnswerOptions $options,
    ) {}
}
