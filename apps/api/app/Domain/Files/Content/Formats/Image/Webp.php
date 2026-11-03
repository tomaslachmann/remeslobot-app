<?php

namespace App\Domain\Files\Content\Formats\Image;

use App\Domain\Files\Content\Formats\MagicFormat;

final class Webp extends MagicFormat
{
    public function name(): string
    {
        return 'webp';
    }

    public function mime(): string
    {
        return 'image/webp';
    }

    protected function aliases(): array
    {
        return ['image/webp'];
    }
}
