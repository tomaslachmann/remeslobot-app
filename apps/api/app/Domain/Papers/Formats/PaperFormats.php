<?php

namespace App\Domain\Papers\Formats;

use App\Domain\Papers\PapersServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr formátů, do kterých jde dokument vykreslit (pod {@see PapersServiceProvider::FORMATS}).
 *
 * TODO(#2287): Excel je další modul, až půjde nainstalovat opravená verze openspout (znovu po 6. 1. 2027).
 *
 * @extends NamedRegistry<PaperFormat>
 */
final class PaperFormats extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Formát dokumentu';
    }

    protected function type(): string
    {
        return PaperFormat::class;
    }
}
