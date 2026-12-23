<?php

namespace App\Domain\Papers\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/** Vznikl rozepsaný dokument s první verzí ({@see BelongsToPaper}). */
final class PaperCreated implements EventType, LinksAggregates
{
    use BelongsToPaper;

    public function name(): string
    {
        return 'paper.created';
    }

    public function payload(): array
    {
        return [...self::owner(), 'number' => Field::integer(), 'block_count' => Field::integer()];
    }
}
