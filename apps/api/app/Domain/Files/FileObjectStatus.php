<?php

namespace App\Domain\Files;

enum FileObjectStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Deleting = 'deleting';
}
