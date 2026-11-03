<?php

namespace App\Domain\Files\Content\Formats\Audio;

use App\Domain\Files\Content\Formats\MagicFormat;
use App\Domain\Files\FileRejected;

final class OggOpus extends MagicFormat
{
    public function name(): string
    {
        return 'ogg_opus';
    }

    public function mime(): string
    {
        return 'audio/ogg';
    }

    protected function aliases(): array
    {
        return ['audio/ogg', 'application/ogg'];
    }

    /** @throws FileRejected */
    public function validate(mixed $stream): void
    {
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

    /** @throws FileRejected */
    private static function reject(): never
    {
        throw new FileRejected(FileRejected::INVALID_CONTENT, 'Zvukový soubor nemá povolený formát.');
    }
}
