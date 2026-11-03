<?php

namespace App\Domain\Files\Scanning\Scanners\Fake;

use App\Domain\Files\Scanning\ScannerUnavailable;
use App\Domain\Files\Scanning\ScanVerdict;
use App\Domain\Files\Scanning\VirusScanner;

/**
 * Kontrola pro testy a vývoj bez ClamAV: zavirovaný je jen obsah s testovacím řetězcem
 * EICAR. Výpadek jde nasimulovat ({@see self::$unavailable}).
 */
final class FakeScanner implements VirusScanner
{
    public const string EICAR = 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

    public bool $unavailable = false;

    public function name(): string
    {
        return 'fake';
    }

    public function scan(mixed $contents): ScanVerdict
    {
        if ($this->unavailable) {
            throw new ScannerUnavailable('Kontrola virů je nedostupná (fake).');
        }

        return str_contains((string) stream_get_contents($contents), self::EICAR) ? ScanVerdict::infected('Eicar-Test-Signature') : ScanVerdict::clean();
    }
}
