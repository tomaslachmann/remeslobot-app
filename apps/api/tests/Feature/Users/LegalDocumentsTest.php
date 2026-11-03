<?php

use App\Domain\Users\Consents\Consents;
use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\LegalText;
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
        foreach (glob($document->current()->directory().'/*') ?: [] as $path) {
            $hashes[substr($path, strlen(base_path()) + 1)] = hash('sha256', (string) file_get_contents($path));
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

        expect($current->version)->toMatch('/^'.LegalText::VERSION_PATTERN.'$/')
            ->and($current->language)->toBe('cs')
            ->and($current->path)->toBeFile()
            ->and($current->hash())->toBe(hash('sha256', (string) file_get_contents($current->path)))
            ->and($current->content())->not->toContain('[NÁVRH');
    }
});

it('souhlasy jsou právní dokumenty, informace o údajích mezi souhlasy není', function () {
    $documents = app(LegalDocuments::class)->names();
    $consents = app(Consents::class)->names();

    expect($documents)->toEqualCanonicalizing(RegistryModules::names('app/Domain/Users', ['Consents', 'LegalDocuments']))
        ->and(array_diff($consents, $documents))->toBe([])
        ->and(array_values(array_diff($documents, $consents)))->toBe(['privacy_notice']);
});

it('příkaz zápisu otisků na nezměněných zněních nic nepřidá', function () {
    $this->artisan('legal-texts:record')
        ->doesntExpectOutputToContain('Zapsáno')
        ->assertSuccessful();
});
