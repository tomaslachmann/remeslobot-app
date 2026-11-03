<?php

namespace App\Domain\Files\Content\Formats\Document;

use App\Domain\Files\Content\Formats\MagicFormat;
use App\Domain\Files\FileRejected;
use XMLReader;

final class Isdoc extends MagicFormat
{
    public function name(): string
    {
        return 'isdoc';
    }

    public function mime(): string
    {
        return 'application/vnd.isdoc+xml';
    }

    protected function aliases(): array
    {
        return ['application/xml', 'text/xml'];
    }

    public function detect(string $header, ?string $magic): bool
    {
        return parent::detect($header, $magic) || ($magic === 'text/plain' && str_starts_with(ltrim($header), '<'));
    }

    /**
     * @param  resource  $stream
     *
     * @throws FileRejected
     */
    public function validate(mixed $stream): void
    {
        $xml = stream_get_contents($stream);
        $reader = new XMLReader;
        if ($xml === false || ! $reader->XML($xml, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new FileRejected(FileRejected::INVALID_CONTENT, 'XML soubor není platný ISDOC.');
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $rootSeen = false;
        $validRoot = false;
        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new FileRejected(FileRejected::INVALID_CONTENT, 'XML soubor nesmí obsahovat DTD.');
                }
                if (! $rootSeen && $reader->nodeType === XMLReader::ELEMENT) {
                    $rootSeen = true;
                    $validRoot = $reader->localName === 'Invoice' && in_array($reader->namespaceURI, ['http://isdoc.cz/namespace/2013', 'http://isdoc.cz/namespace/invoice'], true);
                }
            }
            if ($validRoot && libxml_get_errors() === []) {
                return;
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        throw new FileRejected(FileRejected::INVALID_CONTENT, 'XML soubor není ISDOC.');
    }
}
