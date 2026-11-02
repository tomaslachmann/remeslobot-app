<?php

namespace Tests\Support\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/**
 * Testovací typ události; registruje ho {@see TestEvents::register()}.
 */
final class TestEvent implements EventType
{
    public function name(): string
    {
        return 'test.happened';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'test';
    }

    public function payload(): array
    {
        return ['value' => Field::integer()];
    }
}
