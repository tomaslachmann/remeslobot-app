<?php

namespace App\Domain\Memories\Recall\Subjects\None;

use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use Illuminate\Database\Eloquent\Builder;

/**
 * Paměť bez vazby: jak se ve firmě pracuje („lepidlo bereme u Nováka“). Je společná firmě a Bára
 * ji má v hlavě pořád (zakladatel 10. 11. 2026: „Podle situace“).
 */
final readonly class UnboundRecall implements RecallSubject
{
    public function name(): string
    {
        return MemorySubject::None->value;
    }

    public function standing(Builder $held, MemoryAudience $audience): Builder
    {
        return $held->where('subject_type', MemorySubject::None->value);
    }

    /** Paměť bez vazby má Bára v hlavě pořád, při dotyku se nic dalšího nevybavuje. */
    public function touchedBy(Builder $held, string $id): null
    {
        return null;
    }

    public function named(Memory $memory): null
    {
        return null;
    }

    public function subjectId(Memory $memory): null
    {
        return null;
    }

    public function namedFrom(): array
    {
        return [];
    }
}
