<?php

namespace App\Domain\Files\Content;

use App\Domain\Files\FileRejected;
use finfo;

/** Kontrola kodeku u kontejnerů, které libmagic samo nerozlišuje dostatečně přesně. */
final class AudioContent
{
    /** @param resource $stream */
    public static function validate(mixed $stream, string $mime): void
    {
        rewind($stream);
        if (in_array($mime, ['audio/ogg', 'application/ogg'], true)) {
            $page = fread($stream, 65536);
            if (! is_string($page) || strlen($page) < 28 || substr($page, 0, 5) !== "OggS\x00") {
                self::reject();
            }
            $segments = ord($page[26]);
            $body = 27 + $segments;
            if (strlen($page) < $body + 8 || substr($page, $body, 8) !== 'OpusHead') {
                self::reject();
            }
        }
        if ($mime === 'audio/mpeg') {
            $head = fread($stream, 10);
            if (is_string($head) && strlen($head) === 10 && substr($head, 0, 3) === 'ID3') {
                $size = 0;
                for ($i = 6; $i < 10; $i++) {
                    $byte = ord($head[$i]);
                    if ($byte > 127) {
                        self::reject();
                    }
                    $size = ($size << 7) | $byte;
                }
                $offset = 10 + $size + ((ord($head[5]) & 0x10) !== 0 ? 10 : 0);
                if (fseek($stream, $offset) !== 0) {
                    self::reject();
                }
                $frame = fread($stream, 8192);
                if (! is_string($frame) || (new finfo(FILEINFO_MIME_TYPE))->buffer($frame) !== 'audio/mpeg') {
                    self::reject();
                }
            }
        }
        rewind($stream);
    }

    private static function reject(): never
    {
        throw new FileRejected(FileRejected::INVALID_CONTENT, 'Zvukový soubor nemá povolený formát.');
    }
}
