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
    /** @throws ScannerUnavailable kontrolu teď nejde provést (výpadek, timeout) */
    public function scan(string $contents): ScanVerdict;
}
