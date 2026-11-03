<?php

namespace App\Domain\Files\Scanning;

use App\Domain\Files\FilesServiceProvider;
use App\Support\Registry\Named;

/**
 * Port kontroly virů (#160). Každý adaptér je modul v podsložce `Scanners` registrovaný pod
 * {@see FilesServiceProvider::SCANNERS}; vybírá se jménem v `files.scanner`.
 */
interface VirusScanner extends Named
{
    /**
     * Zkontroluje obsah ze streamu (čte ho od aktuální pozice do konce; zavře ho volající).
     *
     * @param  resource  $contents
     *
     * @throws ScannerUnavailable kontrolu teď nejde provést (výpadek, timeout)
     */
    public function scan(mixed $contents): ScanVerdict;
}
