<?php

namespace App\Domain\Memories\Recall\Subjects\Person;

use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use Illuminate\Database\Eloquent\Builder;

/**
 * Paměť o člověku („zvonit dvakrát, mají psa“): vybaví se, až na něj přijde řeč (zakladatel
 * 10. 11. 2026: „Podle situace“), a s ním i to, co Bára ví o jeho otevřených zakázkách. Co ví
 * o zakázkách dávno hotových, se s člověkem nevybaví; to najde hledáním. Před zákazníkem je to
 * jinak: co o něm řemeslník řekl nebo potvrdil, má v hlavě pořád, protože v paměti tam hledat nemůže.
 */
final readonly class PersonRecall implements RecallSubject
{
    public function __construct(private JobLookup $jobs) {}

    public function name(): string
    {
        return MemorySubject::Person->value;
    }

    /** Fakta o zákazníkovi, se kterým Bára mluví; o koho jde a která fakta, hlídá hranice posluchače. */
    public function standing(Builder $held, MemoryAudience $audience): ?Builder
    {
        return $audience->heldInConversation() ? $held->where('subject_type', MemorySubject::Person->value) : null;
    }

    public function touchedBy(Builder $held, string $id): Builder
    {
        $open = array_map(fn (Job $job): string => $job->id, $this->jobs->forPerson($id));

        return $held->where(fn (Builder $about) => $about->where('person_id', $id)->orWhereIn('job_id', $open));
    }

    /** Jméno člověka; kdo jméno nemá, pozná se podle čísla nebo e-mailu. */
    public function named(Memory $memory): ?string
    {
        return $memory->person?->shownName();
    }

    public function subjectId(Memory $memory): ?string
    {
        return $memory->person_id;
    }

    public function namedFrom(): array
    {
        return ['person.identifiers'];
    }
}
