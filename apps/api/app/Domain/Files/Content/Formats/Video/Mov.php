<?php

namespace App\Domain\Files\Content\Formats\Video;

use App\Domain\Files\Content\Formats\MagicFormat;

final class Mov extends MagicFormat
{
    public function name(): string
    {
        return 'mov';
    }

    public function mime(): string
    {
        return 'video/quicktime';
    }

    protected function aliases(): array
    {
        return ['video/quicktime'];
    }
}
