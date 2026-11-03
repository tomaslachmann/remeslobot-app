<?php

namespace App\Domain\Files\Scanning;

use App\Domain\Files\ScanStatus;

/** Výsledek kontroly: stav (čistý, zavirovaný, nejde ověřit) a název signatury od skeneru. */
final readonly class ScanVerdict
{
    private function __construct(public ScanStatus $status, public ?string $signature) {}

    public static function clean(): self
    {
        return new self(ScanStatus::Clean, null);
    }

    public static function infected(string $signature): self
    {
        return new self(ScanStatus::Infected, $signature);
    }

    /** Skener obsah nedokázal prohlédnout celý (limit velikosti, rozbalovací bomba). */
    public static function unverifiable(string $signature): self
    {
        return new self(ScanStatus::Unverifiable, $signature);
    }

    public function isClean(): bool
    {
        return $this->status === ScanStatus::Clean;
    }
}
