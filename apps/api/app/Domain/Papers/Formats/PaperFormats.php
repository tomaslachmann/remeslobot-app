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
    /**
     * Formáty, které vznikají jen na žádost řemeslníka; PDF mezi nimi není, vzniká samo s každou verzí.
     *
     * @return array<string, PaperFormat> podle jména
     */
    public function onRequest(): array
    {
        return array_filter(array_combine($this->names(), $this->all()), fn (PaperFormat $format): bool => ! $format->rendersItself());
    }

    protected function kind(): string
    {
        return 'Formát dokumentu';
    }

    protected function type(): string
    {
        return PaperFormat::class;
    }
}
