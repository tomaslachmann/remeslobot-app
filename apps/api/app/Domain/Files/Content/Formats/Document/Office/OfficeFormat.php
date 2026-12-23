<?php

namespace App\Domain\Files\Content\Formats\Document\Office;

use App\Domain\Files\Content\ContentFormat;
use App\Domain\Files\FileRejected;

/** Word nebo Excel: ZIP, který se podle typu hlavní části pozná až z celého obsahu ({@see OfficePackage}). */
abstract class OfficeFormat implements ContentFormat
{
    /**
     * Typy hlavní části dokumentu malými písmeny, i varianta s makry: ta se pozná, aby šla odmítnout s důvodem.
     *
     * @return list<string>
     */
    abstract protected function mainTypes(): array;

    public function detect(string $header, ?string $magic): bool
    {
        return str_starts_with($header, "PK\x03\x04");
    }

    public function recognizes(mixed $stream): bool
    {
        return OfficePackage::open($stream)?->hasAnyType($this->mainTypes()) ?? false;
    }

    /** @throws FileRejected */
    public function validate(mixed $stream): void
    {
        $package = OfficePackage::open($stream) ?? throw new FileRejected(FileRejected::INVALID_CONTENT, 'Soubor není platný dokument Office.');
        $package->validate();
    }
}
