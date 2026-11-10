<?php

namespace App\Domain\Memories\Recall\Subjects;

use App\Domain\Memories\MemoriesServiceProvider;
use App\Domain\Memories\Memory;
use App\Support\Registry\NamedRegistry;

/**
 * Registr subjektů vybavování paměti (pod {@see MemoriesServiceProvider::RECALL_SUBJECTS}).
 *
 * @extends NamedRegistry<RecallSubject>
 */
final class RecallSubjects extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Subjekt vybavování paměti';
    }

    protected function type(): string
    {
        return RecallSubject::class;
    }

    /** O kom nebo o čem paměť je: říká to modul jejího subjektu ({@see RecallSubject::named()}). */
    public function nameOf(Memory $memory): ?string
    {
        return $this->find($memory->subject_type->value)?->named($memory);
    }
}
