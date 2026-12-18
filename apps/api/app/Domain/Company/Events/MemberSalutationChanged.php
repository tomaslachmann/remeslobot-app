<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Členovi se změnilo nebo zrušilo oslovení v rozhovoru (#1651). Hodnota je jen u členství, v logu jen verze (ADR 0040). */
final class MemberSalutationChanged implements EventType
{
    public function name(): string
    {
        return 'member.salutation_changed';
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
