<?php

namespace App\Domain\SpendingCap\Cap;

enum SpendingCapState
{
    case Below;
    case Soft;
    case Hard;
}
