<?php

namespace App\Domain\Files\Content;

use App\Domain\Files\FileRejected;
use finfo;
use RuntimeException;
use XMLReader;

/** Potvrzený výčet a limity (#146); velikosti MB zde znamenají milion bajtů. */
final class ContentPolicy
{
    private const array LIMITS = [
        'image/jpeg' => 20_000_000, 'image/png' => 20_000_000, 'image/heic' => 20_000_000,
        // HEIC se v některých kontejnerech hlásí jako HEIF.
        'image/heif' => 20_000_000, 'image/webp' => 20_000_000, 'application/pdf' => 20_000_000,
        'application/xml' => 5_000_000, 'text/xml' => 5_000_000,
        'audio/mp4' => 100_000_000, 'audio/x-m4a' => 100_000_000, 'audio/aac' => 100_000_000, 'audio/x-hx-aac-adts' => 100_000_000,
        'audio/mpeg' => 100_000_000, 'audio/ogg' => 100_000_000, 'application/ogg' => 100_000_000,
        'audio/wav' => 100_000_000, 'audio/x-wav' => 100_000_000, 'audio/vnd.wave' => 100_000_000,
        'video/mp4' => 200_000_000, 'video/quicktime' => 200_000_000,
    ];

    /** @param resource $input */
    public function prepare(mixed $input): PreparedContent
    {
        if (! is_resource($input) || get_resource_type($input) !== 'stream') {
            throw new FileRejected(FileRejected::INVALID_CONTENT, 'Soubor musí být stream.');
        }
        $output = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($output === false) {
            throw new RuntimeException('Dočasný stream nelze vytvořit.');
        }
        try {
            $header = fread($input, 8192);
            if ($header === false || $header === '') {
                throw new FileRejected(FileRejected::INVALID_CONTENT, 'Soubor je prázdný nebo nečitelný.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($header);
            if ($mime === 'text/plain' && str_starts_with(ltrim($header), '<')) {
                $mime = 'application/xml';
            }
            // Některé verze libmagic označují M4A jako video/mp4.
            if ($mime === 'video/mp4' && substr($header, 4, 4) === 'ftyp'
                && in_array(substr($header, 8, 4), ['M4A ', 'M4B ', 'M4P '], true)) {
                $mime = 'audio/mp4';
            }
            if ($mime === 'application/octet-stream' && str_starts_with($header, 'ID3')) {
                $mime = 'audio/mpeg'; // Po načtení ověříme rámec za celým ID3 tagem.
            }
            $limit = is_string($mime) ? self::LIMITS[$mime] ?? null : null;
            if ($limit === null) {
                throw new FileRejected(FileRejected::INVALID_CONTENT, 'Typ souboru není povolený.');
            }
            $hash = hash_init('sha256');
            $size = 0;
            do {
                $size += strlen($header);
                if ($size > $limit) {
                    throw new FileRejected(FileRejected::TOO_LARGE, 'Soubor překračuje povolenou velikost.');
                }
                hash_update($hash, $header);
                if (fwrite($output, $header) !== strlen($header)) {
                    throw new RuntimeException('Dočasný stream nelze zapsat.');
                }
                $header = fread($input, 8192);
                if ($header === false || ($header === '' && ! feof($input))) {
                    throw new RuntimeException('Soubor nelze přečíst.');
                }
            } while ($header !== '');
            rewind($output);
            AudioContent::validate($output, $mime);
            if (in_array($mime, ['application/xml', 'text/xml'], true)) {
                $this->assertIsdoc($output);
                $mime = 'application/vnd.isdoc+xml';
                rewind($output);
            }

            return new PreparedContent($output, hash_final($hash), $mime, $size);
        } catch (\Throwable $e) {
            fclose($output);
            throw $e;
        }
    }

    /** @param resource $stream */
    private function assertIsdoc(mixed $stream): void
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
