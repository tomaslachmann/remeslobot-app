<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Pozvaný uživatel přijal členství. */
final class MemberAccepted implements EventType
{
    public function name(): string
    {
        return 'member.accepted';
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
        return ['user_id' => Field::id()];
    }
}
