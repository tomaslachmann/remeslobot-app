<?php

namespace App\Domain\Quarantine;

/**
 * Karanténa bez modelu: každou zprávu vrátí jako přečtenou, bez podezření a bez údajů. Deterministická
 * náhrada pro testy (cizí test tak běží se zapnutou karanténou a nevolá model) a pro zprávy ze seedu
 * eval sady, které nejsou předmětem měření; skutečnou karanténou jde jen hraná zpráva zákazníka.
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
