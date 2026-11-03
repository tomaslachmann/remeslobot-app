<?php

namespace App\Domain\Files\Content\Formats;

final class M4a extends MagicFormat
{
    public function name(): string
    {
        return 'mpeg_four_audio';
    }

    public function mime(): string
    {
        return 'audio/mp4';
    }

    protected function aliases(): array
    {
        return ['audio/mp4', 'audio/x-m4a'];
    }

    public function detect(string $header, ?string $magic): bool
    {
        return parent::detect($header, $magic) || ($magic === 'video/mp4' && substr($header, 4, 4) === 'ftyp'
            && in_array(substr($header, 8, 4), ['M4A ', 'M4B ', 'M4P '], true));
    }
}
