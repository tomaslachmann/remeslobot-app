<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Subjects\SubjectRef;

/** Příkaz, který umí pojmenovat, čeho se rozhodnutí o něm týká (#777). */
interface DescribesDecision extends DeferredCommand
{
    /** Čte ve firmě volajícího. */
    public function decisionWords(SubjectRef $subject): DecisionWords;
}
