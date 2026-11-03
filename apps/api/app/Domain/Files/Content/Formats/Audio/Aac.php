<?php

namespace App\Domain\Files\Content\Formats\Audio;

use App\Domain\Files\Content\Formats\MagicFormat;

final class Aac extends MagicFormat
{
    public function name(): string
    {
        return 'aac';
    }

    public function mime(): string
    {
        return 'audio/aac';
    }

    protected function aliases(): array
    {
        return ['audio/aac', 'audio/x-hx-aac-adts'];
    }
}
