<?php

namespace App\Domain\Actions;

enum Outcome: string
{
    case Pending = 'pending';
    case Ok = 'ok';
    case RejectedHardLimit = 'rejected_hard_limit';
    case RejectedSignature = 'rejected_signature';
    case Conflict = 'conflict';
}
