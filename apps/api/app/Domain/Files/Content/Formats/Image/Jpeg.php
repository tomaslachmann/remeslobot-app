<?php

namespace App\Domain\Files\Content\Formats\Image;

use App\Domain\Files\Content\Formats\MagicFormat;

final class Jpeg extends MagicFormat
{
    public function name(): string
    {
        return 'jpeg';
    }

    public function mime(): string
    {
        return 'image/jpeg';
    }

    protected function aliases(): array
    {
        return ['image/jpeg'];
    }
}
