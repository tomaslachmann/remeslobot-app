<?php

namespace App\Domain\Proposals;

use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Proposals\Types\AnswerOptions;

/**
 * Návrh, který čeká na rozhodnutí řemeslníka, s odpověďmi, které jeho druh nabízí (výpis pro
 * aplikaci, #170), a s termíny, na které odkazuje (#614).
 *
 * @phpstan-import-type AppointmentPart from AppointmentParts
 */
final readonly class OpenProposal
{
    /** @param list<AppointmentPart> $appointments */
    public function __construct(
        public Proposal $proposal,
        public AnswerOptions $options,
        public array $appointments,
    ) {}
}
