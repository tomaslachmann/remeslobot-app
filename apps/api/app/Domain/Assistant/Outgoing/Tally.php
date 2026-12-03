<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\AttemptFailure;

/**
 * Počítadlo neúspěšných pokusů kanálu ({@see OutgoingChannel::tally()}): kolik pokusů druhu `$failure` už tah
 * spotřeboval. Zákaznické kanály počítají kroky tahu ({@see StepTally}); kanál, který počítá jinak, dá vlastní.
 */
interface Tally
{
    public function count(AssistantTurn $turn, AttemptFailure $failure): int;
}
