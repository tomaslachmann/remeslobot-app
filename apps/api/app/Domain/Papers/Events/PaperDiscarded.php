<?php

namespace App\Domain\Papers\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Rozepsaný dokument se zahodil ({@see BelongsToPaper}). */
final class PaperDiscarded implements EventType, LinksAggregates
{
    use BelongsToPaper;

    public function name(): string
    {
        return 'paper.discarded';
    }

    public function payload(): array
    {
        return self::owner();
    }
}
