<?php

namespace App\Domain\Actions;

enum ActorKind: string
{
    case User = 'user';
    case Tradesman = 'tradesman';
    case CustomerLink = 'customer_link';
    case Assistant = 'assistant';
    case System = 'system';
}
