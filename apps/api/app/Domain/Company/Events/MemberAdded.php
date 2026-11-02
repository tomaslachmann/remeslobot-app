<?php

namespace App\Domain\Company\Events;

use App\Domain\Company\MembershipRole;
use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Uživatel dostal členství ve firmě (CONTEXT: Členství).
 */
final class MemberAdded implements EventType
{
    public function name(): string
    {
        return 'member.added';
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
        return [
            'user_id' => Field::id(),
            'role' => Field::oneOf(...MembershipRole::cases()),
        ];
    }
}
