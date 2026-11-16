<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr subjektů složky (pod {@see AssistantServiceProvider::DOSSIER_SUBJECTS}).
 *
 * @extends NamedRegistry<DossierSubject>
 */
final class DossierSubjects extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Subjekt složky';
    }

    protected function type(): string
    {
        return DossierSubject::class;
    }
}
