<?php

namespace App\Domain\Files\Content\Formats\Audio;

use App\Domain\Files\Content\Formats\MagicFormat;

final class Wav extends MagicFormat
{
    public function name(): string
    {
        return 'wav';
    }

    public function mime(): string
    {
        return 'audio/wav';
    }

    protected function aliases(): array
    {
        return ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'];
    }
}
