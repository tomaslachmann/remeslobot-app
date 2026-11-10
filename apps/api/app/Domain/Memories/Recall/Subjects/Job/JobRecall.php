<?php

namespace App\Domain\Memories\Recall\Subjects\Job;

use App\Domain\Jobs\Job;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use Illuminate\Database\Eloquent\Builder;

/**
 * Paměť o zakázce („klíče jsou pod rohožkou“): vybaví se, až na zakázku přijde řeč (zakladatel
 * 10. 11. 2026: „Podle situace“), a s ní i to, co Bára ví o jejím zákazníkovi. Před zákazníkem
 * má fakta o jeho zakázkách v hlavě pořád, protože v paměti tam hledat nemůže.
 */
final readonly class JobRecall implements RecallSubject
{
    public function name(): string
    {
        return MemorySubject::Job->value;
    }

    /** Fakta o zakázkách zákazníka, se kterým Bára mluví; které zakázky a která fakta, hlídá hranice posluchače. */
    public function standing(Builder $held, MemoryAudience $audience): ?Builder
    {
        return $audience->heldInConversation() ? $held->where('subject_type', MemorySubject::Job->value) : null;
    }

    public function touchedBy(Builder $held, string $id): Builder
    {
        return $held->where(fn (Builder $about) => $about
            ->where('job_id', $id)
            ->orWhereIn('person_id', Job::query()->whereKey($id)->select('customer_person_id')));
    }

    public function named(Memory $memory): ?string
    {
        return $memory->job?->title;
    }

    public function subjectId(Memory $memory): ?string
    {
        return $memory->job_id;
    }

    public function namedFrom(): array
    {
        return ['job'];
    }
}
