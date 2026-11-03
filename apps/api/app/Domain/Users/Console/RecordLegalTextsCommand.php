<?php

namespace App\Domain\Users\Console;

use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\PublishedTexts;
use Illuminate\Console\Command;

/**
 * Zapíše otisky nových znění právních dokumentů do záznamu vydaných znění (#176). Pouští se
 * po přidání nové verze; změněné nebo smazané vydané znění odmítne a nezapíše nic. Mimo
 * produkci (UsersServiceProvider). Že se záznam vůči main jen rozšiřuje, hlídá CI
 * (`scripts/check-published-legal-texts.mjs`).
 */
final class RecordLegalTextsCommand extends Command
{
    protected $signature = 'legal-texts:record';

    protected $description = 'Zapíše otisky nových znění podmínek, souhlasů a informace o údajích.';

    public function handle(LegalDocuments $documents, PublishedTexts $published): int
    {
        $result = $published->record($documents->all());

        foreach ($result['problems'] as $problem) {
            $this->error($problem);
        }

        foreach ($result['added'] as $path) {
            $this->info("Zapsáno: {$path}");
        }

        return $result['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
