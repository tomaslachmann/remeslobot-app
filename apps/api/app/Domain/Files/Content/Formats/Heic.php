<?php

namespace App\Domain\Files\Content\Formats;

final class Heic extends MagicFormat
{
    public function name(): string
    {
        return 'heic';
    }

    public function mime(): string
    {
        return 'image/heic';
    }

    protected function aliases(): array
    {
        return ['image/heic', 'image/heif'];
    }
}
