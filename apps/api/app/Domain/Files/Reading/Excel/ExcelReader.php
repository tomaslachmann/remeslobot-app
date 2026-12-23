<?php

namespace App\Domain\Files\Reading\Excel;

use App\Domain\Files\Reading\FileReader;
use App\Domain\Files\Reading\ReaderProcess;

/** Excel (.xlsx): každý list, i skrytý, jako nadpis a tabulka uložených hodnot; u vzorce jeho poslední výsledek. */
final class ExcelReader implements FileReader
{
    public function name(): string
    {
        return 'excel';
    }

    public function mimes(): array
    {
        return ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
    }

    public function read(string $path): ?string
    {
        return ReaderProcess::pandoc('xlsx', $path);
    }
}
