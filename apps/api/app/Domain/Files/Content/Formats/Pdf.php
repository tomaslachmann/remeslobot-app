<?php

namespace App\Domain\Files\Content\Formats;

final class Pdf extends MagicFormat
{
    public function name(): string
    {
        return 'pdf';
    }

    public function mime(): string
    {
        return 'application/pdf';
    }

    protected function aliases(): array
    {
        return ['application/pdf'];
    }
}
