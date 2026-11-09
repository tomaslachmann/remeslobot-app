<?php

namespace App\Domain\Company\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;

/** Členovi se změnilo výchozí místo. Adresa ani poloha jsou jen u členství, v logu jen verze (ADR 0040). */
final class HomeBaseChanged implements EventType
{
    public function name(): string
    {
        return 'member.home_base_changed';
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
