<?php

namespace App\Domain\Files\Reading;

use App\Support\Registry\NamedRegistry;

/**
 * Registr čteček textu z dokumentů (#2284).
 *
 * @extends NamedRegistry<FileReader>
 */
final class FileReaders extends NamedRegistry
{
    /** Čtečka, která čte daný typ obsahu; `null` = z takového souboru text číst neumíme (obrázek, zvuk). */
    public function for(string $mime): ?FileReader
    {
        return array_find($this->all(), fn (FileReader $reader): bool => in_array($mime, $reader->mimes(), true));
    }

    protected function kind(): string
    {
        return 'Čtečka souboru';
    }

    protected function type(): string
    {
        return FileReader::class;
    }
}
