<?php

namespace App\Domain\Proposals\Subjects\Notebook;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Notebook\PersonErasure\NotebookErasureStep;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;

/**
 * Oznámení nad záznamem Zápisníku (#300): připomínka, kterou v čas pošle kód řemeslníkovi samotnému. Záznam patří
 * firmě, oznámení vidí každý její uživatel (každý je vlastník). Zákazník záznam nemá a podnět pro myšlení z oznámení
 * nevzniká: čas hlídá kód, Bára se nad tím nezamýšlí.
 */
final readonly class NotebookEntrySubject implements SubjectsOfPersons
{
    public const string NAME = 'notebook_entry';

    public function name(): string
    {
        return self::NAME;
    }

    public function assertExists(string $id): void
    {
        AggregateLookup::find(NotebookEntry::class, $id);
    }

    public function customerId(string $id): ?string
    {
        return null;
    }

    public function roomIds(array $ids): array
    {
        return [];
    }

    public function ownedBySubjectUser(): bool
    {
        return false;
    }

    public function cueSubject(string $id): ?CueSubject
    {
        return null;
    }

    public function mergedIds(string $id): array
    {
        return [$id];
    }

    /**
     * Záznamy, které výmaz smaže ({@see NotebookErasureStep::entries()}), a záznamy, které už neexistují: záznam maže jen výmaz člověka ({@see NotebookErasureStep})
     * a na pořadí kroků výmazu nezáleží, takže oznámení o připomínce smazaného záznamu (`notice` s jeho textem) patří
     * vymazanému, ať krok Zápisníku běžel dřív, nebo později.
     */
    public function idsOfPersons(array $personIds): array
    {
        $entries = NotebookErasureStep::entries(app(JobTenures::class)->ofPersons($personIds))->get(['id'])->map(fn (NotebookEntry $entry): string => $entry->id)->all();
        $orphaned = Proposal::query()->where('subject_type', self::NAME)->whereNotIn('subject_id', NotebookEntry::query()->select('id'))
            ->get(['subject_id'])->map(fn (Proposal $proposal): string => $proposal->subject_id)->all();

        return array_values(array_unique([...$entries, ...$orphaned]));
    }
}
