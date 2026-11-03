<?php

namespace App\Domain\Files\Content\Formats\Image;

use App\Domain\Files\Content\Formats\MagicFormat;

final class Png extends MagicFormat
{
    public function name(): string
    {
        return 'png';
    }

    public function mime(): string
    {
        return 'image/png';
    }

    protected function aliases(): array
    {
        return ['image/png'];
    }
}
