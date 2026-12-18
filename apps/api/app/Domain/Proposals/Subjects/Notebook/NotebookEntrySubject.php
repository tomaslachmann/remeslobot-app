<?php

namespace App\Domain\Proposals\Subjects\Notebook;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Events\CueSubject;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Proposals\Subjects\ProposalSubject;

/**
 * Oznámení nad záznamem Zápisníku (#300): připomínka, kterou v čas pošle kód řemeslníkovi samotnému. Záznam patří
 * firmě, oznámení vidí každý její uživatel (každý je vlastník). Zákazník záznam nemá a podnět pro myšlení z oznámení
 * nevzniká: čas hlídá kód, Bára se nad tím nezamýšlí.
 */
final readonly class NotebookEntrySubject implements ProposalSubject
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
}
