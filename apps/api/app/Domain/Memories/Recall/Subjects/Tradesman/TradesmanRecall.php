<?php

namespace App\Domain\Memories\Recall\Subjects\Tradesman;

use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use Illuminate\Database\Eloquent\Builder;

/**
 * Paměť o řemeslníkovi: jeho slovník a zvyky („kolínko = přechodová lišta“, „mezi 12 a 13 má
 * klid“) má Bára v hlavě pořád, v každém rozhovoru s ním (zakladatel 10. 11. 2026: „Podle
 * situace“). Čí paměť to je, hlídá už hranice posluchače: zvyky kolegy se sem nedostanou.
 */
final readonly class TradesmanRecall implements RecallSubject
{
    public function name(): string
    {
        return MemorySubject::Tradesman->value;
    }

    public function standing(Builder $held, MemoryAudience $audience): Builder
    {
        return $held->where('subject_type', MemorySubject::Tradesman->value);
    }

    /** Zvyky řemeslníka má Bára v hlavě pořád, při dotyku se nic dalšího nevybavuje. */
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
