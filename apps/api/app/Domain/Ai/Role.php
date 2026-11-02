<?php

namespace App\Domain\Ai;

enum Role: string
{
    case User = 'user';
    case Assistant = 'assistant';
}
