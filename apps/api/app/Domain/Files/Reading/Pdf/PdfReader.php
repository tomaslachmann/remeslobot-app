<?php

namespace App\Domain\Files\Reading\Pdf;

use App\Domain\Files\Reading\FileReader;
use App\Domain\Files\Reading\ReaderProcess;

/** Textová vrstva PDF s rozložením sloupců; sken bez ní dá prázdný text, obrázky se nečtou. */
final class PdfReader implements FileReader
{
    public function name(): string
    {
        return 'pdf';
    }

    public function mimes(): array
    {
        return ['application/pdf'];
    }

    public function read(string $path): ?string
    {
        return ReaderProcess::output(['pdftotext', '-q', '-layout', '-enc', 'UTF-8', $path, '-']);
    }
}
