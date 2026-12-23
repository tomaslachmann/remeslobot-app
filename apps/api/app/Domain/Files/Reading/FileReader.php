<?php

namespace App\Domain\Files\Reading;

use App\Support\Registry\Named;

/**
 * Čtečka textu z dokumentu pro model (#2284): jeden modul na formát. Kterou použít, najde registr
 * ({@see FileReaders}) podle typu obsahu z modulu Files; jádro se podle formátu nevětví.
 */
interface FileReader extends Named
{
    /** @return list<string> typy obsahu (MIME z modulu Files), které čtečka umí */
    public function mimes(): array;

    /**
     * Text souboru s tabulkami, prázdný u souboru bez textu (sken); `null`, když přečíst nejde (poškozený, zamčený
     * heslem, moc velký na meze {@see ReaderProcess}). Délku krátí až {@see FileText}. Výpadek prostředí (chybí
     * nástroj) je `RuntimeException`.
     */
    public function read(string $path): ?string;
}
