<?php

namespace App\Domain\Files\Content\Formats;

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
