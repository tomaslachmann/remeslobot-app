<?php

namespace App\Domain\Proposals;

/**
 * Jak návrh dopadl, když ho exekutor po rozhodnutí vyřídil. Společný slovník všech druhů
 * návrhů: místnost i rozhovor ukážou „schváleno“, „zamítnuto“, „odpovězeno“ nebo „staženo“.
 */
enum SettlementOutcome: string
{
    case Approved = 'approved';
    case Declined = 'declined';
    case Answered = 'answered';
    case Withdrawn = 'withdrawn';
}
