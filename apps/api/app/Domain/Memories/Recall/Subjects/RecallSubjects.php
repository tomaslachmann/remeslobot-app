<?php

namespace App\Domain\Memories\Recall\Subjects;

use App\Domain\Memories\MemoriesServiceProvider;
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
}
