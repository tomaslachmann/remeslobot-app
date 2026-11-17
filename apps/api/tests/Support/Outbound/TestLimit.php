<?php

namespace Tests\Support\Outbound;

use App\Domain\Rooms\Outbound\Limits\OutboundLimit;
use App\Domain\Rooms\RoomMessage;

/**
 * Strop registrovaný jen v testu (#1128): vyčerpaný, když je zapnutý. Dispečer ho obslouží
 * bez jediné změny a bez nového sloupce.
 */
final class TestLimit implements OutboundLimit
{
    public static bool $reached = false;

    public function name(): string
    {
        return 'test_limit';
    }

    public function question(): ?string
    {
        return null;
    }

    public function reached(RoomMessage $message, string $localDate): bool
    {
        return self::$reached;
    }
}
