<?php

namespace App\Domain\Assistant\Tools\Outcome;

/**
 * Na které karty výsledek odkazuje. Otázka může čekat mimo tah. Čekající karta
 * může být starší než volání a předložená karta může pocházet i z odmítnutí.
 */
final class ToolCards
{
    /** @param  list<string>  $presentedIds */
    public function __construct(
        public readonly ?string $pendingQuestion = null,
        public private(set) ?string $waitingId = null,
        public private(set) array $presentedIds = [],
    ) {}

    public function waiting(string $id): self
    {
        $copy = clone $this;
        $copy->waitingId = $id;

        return $copy;
    }

    public function about(string $id): self
    {
        $copy = clone $this;
        $copy->presentedIds = [$id];

        return $copy;
    }
}
