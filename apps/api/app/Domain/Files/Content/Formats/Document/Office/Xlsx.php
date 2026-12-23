<?php

namespace App\Domain\Files\Content\Formats\Document\Office;

final class Xlsx extends OfficeFormat
{
    public function name(): string
    {
        return 'xlsx';
    }

    public function mime(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    protected function mainTypes(): array
    {
        return [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
            'application/vnd.ms-excel.sheet.macroenabled.main+xml',
        ];
    }
}
