<?php

namespace App\Domain\Files\Scanning\Scanners\Fake;

use App\Domain\Files\Scanning\ScannerUnavailable;
use App\Domain\Files\Scanning\ScanVerdict;
use App\Domain\Files\Scanning\VirusScanner;

/**
 * Kontrola pro testy a lokální vývoj bez ClamAV: zavirovaný je jen obsah s testovacím
 * řetězcem EICAR, neověřitelný obsah s {@see self::LIMITS_EXCEEDED}. Výpadek jde nasimulovat
 * ({@see self::$unavailable}). Mimo testy a lokální vývoj ho nejde zvolit.
 */
final class FakeScanner implements VirusScanner
{
    public const string EICAR = 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

    /** Obsah s tímto řetězcem „nejde ověřit“, jako by překročil limity skeneru. */
    public const string LIMITS_EXCEEDED = 'FAKE-SCANNER-LIMITS-EXCEEDED';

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

        $bytes = (string) stream_get_contents($contents);

        return match (true) {
            str_contains($bytes, self::EICAR) => ScanVerdict::infected('Eicar-Test-Signature'),
            str_contains($bytes, self::LIMITS_EXCEEDED) => ScanVerdict::unverifiable('Heuristics.Limits.Exceeded.MaxFileSize'),
            default => ScanVerdict::clean(),
        };
    }
}
