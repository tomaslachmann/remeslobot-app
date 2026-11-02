<?php

namespace App\Domain\Proposals;

/**
 * Jak návrh dopadl, když ho exekutor po rozhodnutí vyřídil. Společný slovník všech druhů
 * návrhů: místnost i rozhovor ukážou „schváleno“, „zamítnuto“, „odpovězeno“, „staženo“,
 * nebo „neprovedeno“, když schválený odložený příkaz odmítla akce (hranice, stav).
 */
enum SettlementOutcome: string
{
    case Approved = 'approved';
    case Declined = 'declined';
    case Answered = 'answered';
    case Withdrawn = 'withdrawn';
    case Failed = 'failed';
}
