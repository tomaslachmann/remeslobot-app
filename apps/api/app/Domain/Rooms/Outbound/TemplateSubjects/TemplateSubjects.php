<?php

namespace App\Domain\Rooms\Outbound\TemplateSubjects;

use App\Support\Registry\NamedRegistry;

/**
 * Registr předmětů e-mailu podle šablony zprávy ({@see TemplateSubject}).
 *
 * @extends NamedRegistry<TemplateSubject>
 */
final class TemplateSubjects extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Předmět e-mailu šablony';
    }

    protected function type(): string
    {
        return TemplateSubject::class;
    }
}
