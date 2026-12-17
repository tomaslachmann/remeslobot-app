<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Členovi se změnilo oslovení (tykání, nebo vykání). Hodnota je jen u členství, v logu jen verze (ADR 0040). */
final class TradesmanAddressChanged implements EventType
{
    public function name(): string
    {
        return 'member.address_changed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'membership';
    }

    public function payload(): array
    {
        return ['version' => Field::integer()];
    }
}
