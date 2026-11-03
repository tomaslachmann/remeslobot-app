<?php

use App\Domain\Users\Consents\Consents;
use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\PublishedTexts;
use Tests\Support\Arch\RegistryModules;

/*
 * Právní dokumenty (#176): znění v repu po verzích, otisk SHA-256 počítá kód. Otisky tady
 * test počítá sám ze souborů; opsaný otisk v testu ani v kódu není.
 */

/** @return array<string, string> otisk podle cesty vůči `apps/api`, spočítaný ze souborů */
function legalTextHashes(): array
{
    $hashes = [];

    foreach (app(LegalDocuments::class)->all() as $document) {
        foreach ($document->current()->history() as $text) {
            $path = $text->relativeTo(base_path());
            $hashes[$path] = hash('sha256', (string) file_get_contents(base_path($path)));
        }
    }

    ksort($hashes);

    return $hashes;
}

it('vydané znění se nemění: změna textu bez nové verze neprojde', function () {
    $recorded = json_decode((string) file_get_contents(app_path('Domain/Users/LegalDocuments/published.json')), true);

    // Nové znění bez záznamu, změněné i smazané vydané znění se tu projeví rozdílem;
    // záznam doplní jen `php artisan legal-texts:record`, změněné znění odmítne.
    expect(legalTextHashes())->toBe($recorded);
});

it('každý dokument ukazuje aktuální znění: verzi, jazyk, cestu a otisk ze souboru', function () {
    foreach (app(LegalDocuments::class)->all() as $document) {
        $current = $document->current();
        $file = base_path($current->relativeTo(base_path()));

        expect($current->version)->toMatch('/^'.LegalText::VERSION_PATTERN.'$/')
            ->and($current->language)->toBe('cs')
            ->and($file)->toBeFile()
            ->and($current->hash())->toBe(hash('sha256', (string) file_get_contents($file)))
            // Značky [NÁVRH] z draftu do znění nepatří, text pasáží ano (zakladatel u #187, Z1).
            ->and($current->content())->not->toContain('[NÁVRH');
    }
});

it('verze uvedená ve znění sedí s verzí souboru a nová verze má jiný text než stará', function () {
    foreach (app(LegalDocuments::class)->all() as $document) {
        $history = $document->current()->history();

        foreach ($history as $text) {
            // Hlavičku „Verze: …“ mají dokumenty ke čtení; texty obrazovky registrace ji nemají.
            preg_match_all('/^Verze: ('.LegalText::VERSION_PATTERN.')/m', $text->content(), $stated);
            expect(array_unique($stated[1]))->toBeIn([[], [$text->version]]);
        }

        expect(array_unique(array_map(fn (LegalText $text) => $text->hash(), $history)))->toHaveCount(count($history));
    }
});

it('souhlasy jsou právní dokumenty, informace o údajích ani texty registrace mezi souhlasy nejsou', function () {
    $documents = app(LegalDocuments::class)->names();
    $consents = app(Consents::class)->names();

    expect($documents)->toEqualCanonicalizing(RegistryModules::names('app/Domain/Users', ['Consents', 'LegalDocuments']))
        ->and(array_diff($consents, $documents))->toBe([])
        ->and(array_values(array_diff($documents, $consents)))->toEqualCanonicalizing(['privacy_notice', 'registration_texts']);
});

it('příkaz zapisuje otisky jen do záznamu z kontejneru, repo nemění', function () {
    // Dočasná kopie záznamu: test nesmí zapsat otisk do repa, jinak by nová verze bez
    // zapsaného otisku byla v dalším běhu zelená.
    $record = tempnam(sys_get_temp_dir(), 'published');
    copy(app_path('Domain/Users/LegalDocuments/published.json'), $record);
    $this->app->instance(PublishedTexts::class, new PublishedTexts($record, base_path()));

    try {
        $this->artisan('legal-texts:record')->doesntExpectOutputToContain('Zapsáno')->assertSuccessful();

        file_put_contents($record, "{}\n");
        $this->artisan('legal-texts:record')->expectsOutputToContain('Zapsáno')->assertSuccessful();
        expect(json_decode((string) file_get_contents($record), true))->toBe(legalTextHashes());
    } finally {
        unlink($record);
    }
});
