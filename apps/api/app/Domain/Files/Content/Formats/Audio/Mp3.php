<?php

namespace App\Domain\Files\Content\Formats\Audio;

use App\Domain\Files\Content\Formats\MagicFormat;
use App\Domain\Files\FileRejected;
use finfo;

final class Mp3 extends MagicFormat
{
    public function name(): string
    {
        return 'mpeg_audio';
    }

    public function mime(): string
    {
        return 'audio/mpeg';
    }

    protected function aliases(): array
    {
        return ['audio/mpeg'];
    }

    public function detect(string $header, ?string $magic): bool
    {
        return parent::detect($header, $magic) || ($magic === 'application/octet-stream' && str_starts_with($header, 'ID3'));
    }

    /** @throws FileRejected */
    public function validate(mixed $stream): void
    {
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

    /** @throws FileRejected */
    private static function reject(): never
    {
        throw new FileRejected(FileRejected::INVALID_CONTENT, 'Zvukový soubor nemá povolený formát.');
    }
}
