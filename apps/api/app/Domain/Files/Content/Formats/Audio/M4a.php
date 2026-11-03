<?php

namespace App\Domain\Files\Content\Formats\Audio;

use App\Domain\Files\Content\Formats\IsoMedia;
use App\Domain\Files\Content\Formats\MagicFormat;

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
        return parent::detect($header, $magic) || ($magic === 'video/mp4' && IsoMedia::hasAudioBrand($header));
    }
}
