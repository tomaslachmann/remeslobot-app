<?php

namespace App\Domain\Files\Reading\Word;

use App\Domain\Files\Reading\FileReader;
use App\Domain\Files\Reading\ReaderProcess;

/** Word (.docx): nadpisy, odstavce, seznamy a tabulky; záhlaví, zápatí a komentáře pandoc vynechá. */
final class WordReader implements FileReader
{
    public function name(): string
    {
        return 'word';
    }

    public function mimes(): array
    {
        return ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
    }

    public function read(string $path): ?string
    {
        return ReaderProcess::pandoc('docx', $path);
    }
}
