<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

final class PhoneRegionChanged implements EventType
{
    public function name(): string
    {
        return 'company.phone_region_changed';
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
