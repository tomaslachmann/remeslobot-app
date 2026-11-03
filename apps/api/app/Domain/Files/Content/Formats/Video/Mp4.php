<?php

namespace App\Domain\Files\Content\Formats\Video;

use App\Domain\Files\Content\Formats\IsoMedia;
use App\Domain\Files\Content\Formats\MagicFormat;

final class Mp4 extends MagicFormat
{
    public function name(): string
    {
        return 'mpeg_four_video';
    }

    public function mime(): string
    {
        return 'video/mp4';
    }

    protected function aliases(): array
    {
        return ['video/mp4'];
    }

    public function detect(string $header, ?string $magic): bool
    {
        return parent::detect($header, $magic) && ! IsoMedia::hasAudioBrand($header);
    }
}
