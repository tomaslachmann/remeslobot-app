<?php

namespace App\Domain\Actions;

enum Outcome: string
{
    case Pending = 'pending';
    case Ok = 'ok';
    case RejectedHardLimit = 'rejected_hard_limit';
    case RejectedSignature = 'rejected_signature';
    case Conflict = 'conflict';
    /** Akce příkaz odmítla podle stavu nebo vstupu ({@see Rejection}); kód důvodu je v datech. */
    case Rejected = 'rejected';
}
