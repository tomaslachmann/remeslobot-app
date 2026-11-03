<?php

namespace App\Domain\Events\Internal\Blocked;

enum BlockStatus: string
{
    case Retrying = 'retrying';
    case Stopped = 'stopped';
}
