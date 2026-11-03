<?php

namespace App\Domain\Files\Subjects;

use App\Support\Registry\NamedRegistry;

/** @extends NamedRegistry<FileSubject> */
final class FileSubjectTypes extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Subjekt souboru';
    }

    protected function type(): string
    {
        return FileSubject::class;
    }
}
