<?php

namespace App\Domain\Files;

enum Origin: string
{
    case Incoming = 'incoming';
    case System = 'system';
}
