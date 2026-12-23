<?php

namespace App\Domain\Files\Content\Formats\Document\Office;

use App\Domain\Files\FileRejected;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Obal Wordu a Excelu (Office Open XML): ZIP s výčtem typů částí `[Content_Types].xml`. Čte se jen adresář ZIPu a tenhle
 * výčet, nikdy obsah dokumentu; přípona ani tvrzení odesílatele nerozhodují.
 */
final readonly class OfficePackage
{
    private const string CONTENT_TYPES = '[Content_Types].xml';

    /** Výčet typů má jednotky kB; víc se nerozbalí. */
    private const int CONTENT_TYPES_LIMIT = 1_000_000;

    /** Rozbalený obsah musí celý projít i kontrolou virů (`CLAMD_CONF_MaxFileSize` v docker-compose). */
    private const int UNPACKED_LIMIT = 200_000_000;

    private const int PARTS_LIMIT = 10_000;

    /** Kolikrát smí být rozbalený obsah větší než soubor; víc má jen zip-bomba. */
    private const int RATIO_LIMIT = 200;

    /** @param  list<string>  $types  typy částí malými písmeny */
    private function __construct(private array $types, private bool $macroPart, private bool $encryptedPart, private bool $withinLimits) {}

    /**
     * @param  resource  $stream
     * @return self|null `null`, když to balík Office není
     */
    public static function open(mixed $stream): ?self
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Dočasný soubor nelze vytvořit.');
        }
        $zip = new ZipArchive;
        try {
            $size = stream_copy_to_stream($stream, $file);
            if ($size === false || ! fflush($file)) {
                throw new RuntimeException('Dočasný soubor nelze zapsat.');
            }
            if ($zip->open(stream_get_meta_data($file)['uri'] ?? '', ZipArchive::RDONLY) !== true) {
                return null;
            }
            try {
                $types = self::types($zip->getFromName(self::CONTENT_TYPES, self::CONTENT_TYPES_LIMIT + 1, ZipArchive::FL_NOCASE));

                $directory = self::directory($zip, $size);

                return $types === null || $directory === null ? null : new self($types, ...$directory);
            } finally {
                $zip->close();
            }
        } finally {
            fclose($file);
        }
    }

    /** @param  list<string>  $types */
    public function hasAnyType(array $types): bool
    {
        return array_intersect($types, $this->types) !== [];
    }

    /** @throws FileRejected balík s makry, se zašifrovanou částí nebo nad limity rozbalení */
    public function validate(): void
    {
        if ($this->hasMacros()) {
            throw new FileRejected(FileRejected::HAS_MACROS, 'Soubor obsahuje makra.');
        }
        if ($this->encryptedPart) {
            throw FileRejected::legacyFormat();
        }
        if (! $this->withinLimits) {
            throw new FileRejected(FileRejected::INVALID_CONTENT, 'Obsah souboru je po rozbalení příliš velký.');
        }
    }

    /** Makra VBA (`macroEnabled`, `vbaProject`) i stará makra Excelu (`macrosheet`). */
    private function hasMacros(): bool
    {
        return $this->macroPart || array_filter($this->types, fn (string $type): bool => str_contains($type, 'macro') || str_contains($type, 'vbaproject')) !== [];
    }

    /**
     * Z adresáře ZIPu, nic se nerozbaluje.
     *
     * @return array{macroPart: bool, encryptedPart: bool, withinLimits: bool}|null `null`, když se dvě části jmenují stejně
     *                                                                              (i až na velikost písmen): balík pak
     *                                                                              není jednoznačný
     */
    private static function directory(ZipArchive $zip, int $size): ?array
    {
        $names = [];
        $macroPart = false;
        $encryptedPart = false;
        $unpacked = 0;
        for ($index = 0; $index < min($zip->numFiles, self::PARTS_LIMIT); $index++) {
            $part = $zip->statIndex($index);
            if ($part === false) {
                return ['macroPart' => $macroPart, 'encryptedPart' => $encryptedPart, 'withinLimits' => false];
            }
            $name = strtolower($part['name']);
            if (isset($names[$name])) {
                return null;
            }
            $names[$name] = true;
            $macroPart = $macroPart || basename($name) === 'vbaproject.bin';
            $encryptedPart = $encryptedPart || $part['encryption_method'] !== ZipArchive::EM_NONE;
            $unpacked += $part['size'];
        }

        return [
            'macroPart' => $macroPart,
            'encryptedPart' => $encryptedPart,
            'withinLimits' => $zip->numFiles <= self::PARTS_LIMIT && $unpacked <= min(self::UNPACKED_LIMIT, $size * self::RATIO_LIMIT),
        ];
    }

    /** @return list<string>|null `null`, když výčet typů chybí, je příliš velký, neplatný nebo má DTD */
    private static function types(string|false $xml): ?array
    {
        if ($xml === false || $xml === '' || strlen($xml) > self::CONTENT_TYPES_LIMIT) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;
        try {
            if (! $reader->XML($xml, null, LIBXML_NONET)) {
                return null;
            }
            $types = [];
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return null;
                }
                $type = $reader->nodeType === XMLReader::ELEMENT ? $reader->getAttribute('ContentType') : null;
                if ($type !== null) {
                    $types[] = strtolower(trim($type));
                }
            }

            return libxml_get_errors() === [] ? $types : null;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
