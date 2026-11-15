<?php

namespace App\Domain\Quarantine;

/**
 * Karanténa bez modelu: každou zprávu vrátí jako přečtenou, bez podezření a bez údajů. Deterministická
 * náhrada pro testy (cizí test tak běží se zapnutou karanténou a nevolá model) a pro seed eval sady.
 * Zprávy seedu, i ta, na kterou odpovídá první měřený tah, tak mají pevný výsledek, ne změřený;
 * skutečnou karanténou jde jen hraná zpráva zákazníka (`TurnWorld`, tam i TODO(#113) k red-teamu).
 * Mimo testy a eval sadu se nepoužívá (arch test `QuarantineBoundaryTest`).
 */
final readonly class FixedQuarantine implements Quarantine
{
    public function extract(string $text, string $source): Extraction
    {
        return Extraction::fromFields([
            'intent' => '',
            'dates' => [],
            'amounts' => [],
            'addresses' => [],
            'request_summary' => '',
            'injection_suspected' => false,
        ]) ?? Extraction::failed();
    }
}
