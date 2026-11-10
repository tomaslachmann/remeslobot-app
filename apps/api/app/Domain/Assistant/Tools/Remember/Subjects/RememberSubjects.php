<?php

namespace App\Domain\Assistant\Tools\Remember\Subjects;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr subjektů paměti pro nástroj `remember` (pod {@see AssistantServiceProvider::REMEMBER_SUBJECTS}).
 *
 * @extends NamedRegistry<RememberSubject>
 */
final class RememberSubjects extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Subjekt paměti';
    }

    protected function type(): string
    {
        return RememberSubject::class;
    }
}
