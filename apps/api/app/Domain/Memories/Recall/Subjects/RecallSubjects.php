<?php

namespace App\Domain\Memories\Recall\Subjects;

use App\Domain\Memories\MemoriesServiceProvider;
use App\Domain\Memories\Memory;
use App\Domain\Memories\Recall\Touched;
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

    /** Totéž jako subjekt paměti a ID ({@see RecallSubject::subjectId()}); `null`, když subjekt adresu nemá. */
    public function subjectOf(Memory $memory): ?Touched
    {
        $id = $this->find($memory->subject_type->value)?->subjectId($memory);

        return $id === null ? null : new Touched($memory->subject_type, $id);
    }
}
