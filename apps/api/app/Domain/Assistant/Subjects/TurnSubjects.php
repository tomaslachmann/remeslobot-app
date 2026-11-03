<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr subjektů tahu (pod {@see AssistantServiceProvider::SUBJECTS}).
 *
 * @extends NamedRegistry<TurnSubject>
 */
final class TurnSubjects extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Subjekt tahu';
    }

    protected function type(): string
    {
        return TurnSubject::class;
    }
}
