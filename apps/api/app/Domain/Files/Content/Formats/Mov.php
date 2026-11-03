<?php

namespace App\Domain\Files\Content\Formats;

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
