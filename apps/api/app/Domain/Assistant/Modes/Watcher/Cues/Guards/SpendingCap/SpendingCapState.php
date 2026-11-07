<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap;

enum SpendingCapState
{
    case Below;
    case Soft;
    case Hard;
}
