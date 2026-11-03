<?php

namespace App\Domain\Files\Content\Formats;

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
}
