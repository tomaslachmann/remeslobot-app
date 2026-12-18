<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

final class AssistantPairChosen implements EventType
{
    public function name(): string
    {
        return 'company.assistant_pair_chosen';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'company';
    }

    public function payload(): array
    {
        return ['version' => Field::integer()];
    }
}
