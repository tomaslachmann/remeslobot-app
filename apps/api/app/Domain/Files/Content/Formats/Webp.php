<?php

namespace App\Domain\Files\Content\Formats;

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
