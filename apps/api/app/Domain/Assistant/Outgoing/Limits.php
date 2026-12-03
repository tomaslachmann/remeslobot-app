<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\Tools\AttemptFailure;

/**
 * Stropy pokusů kanálu ({@see OutgoingChannel}): každý druh neúspěchu má vlastní strop a do cizího se nepočítá
 * (#1716). Posledním neúspěchem kteréhokoli druhu pokusy došly.
 */
final readonly class Limits
{
    /**
     * @param  int  $findings  kolik nálezů (kontrola, strop brány) tah unese
     * @param  int  $formal  kolik formálních neúspěchů tah unese
     * @param  string  $spent  co Bára dostane, když pokusy došly
     * @param  bool  $endsTurn  končí tím tah? Jinak dostane Bára chybu a tah jde dál.
     */
    public function __construct(public int $findings, public int $formal, public string $spent, public bool $endsTurn) {}

    /** Strop druhu `$failure`. */
    public function of(AttemptFailure $failure): int
    {
        return $failure === AttemptFailure::Finding ? $this->findings : $this->formal;
    }
}
