<?php

namespace App\Domain\Files\Content\Formats\Document\Office;

use App\Domain\Files\Content\Formats\MagicFormat;
use App\Domain\Files\FileRejected;

/**
 * Starý binární obal Office (.doc, .xls), ve kterém je i Word a Excel zamčený heslem. Pozná se jen proto, aby odmítnutí
 * neslo důvod; nepřijme se nikdy: makra v něm nejdou levně poznat a zamčený obsah nepřečte ani kontrola virů.
 */
final class LegacyOffice extends MagicFormat
{
    public function name(): string
    {
        return 'legacy_office';
    }

    public function mime(): string
    {
        return 'application/x-ole-storage';
    }

    protected function aliases(): array
    {
        return [];
    }

    public function detect(string $header, ?string $magic): bool
    {
        return str_starts_with($header, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1");
    }

    /** @throws FileRejected */
    public function validate(mixed $stream): void
    {
        throw new FileRejected(FileRejected::LEGACY_FORMAT, 'Soubor je ve starém formátu Office nebo zamčený heslem.');
    }
}
