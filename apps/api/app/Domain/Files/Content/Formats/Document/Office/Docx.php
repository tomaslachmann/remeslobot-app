<?php

namespace App\Domain\Files\Content\Formats\Document\Office;

final class Docx extends OfficeFormat
{
    public function name(): string
    {
        return 'docx';
    }

    public function mime(): string
    {
        return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    }

    protected function mainTypes(): array
    {
        return [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
            'application/vnd.ms-word.document.macroenabled.main+xml',
        ];
    }
}
