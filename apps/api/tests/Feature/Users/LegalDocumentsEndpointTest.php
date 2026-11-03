<?php

use App\Domain\Users\Consents\Consents;
use App\Domain\Users\LegalDocuments\LegalDocument;
use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use Tests\Support\Kontrakt;
use Tests\Support\Users\SignIns;

/*
 * Endpoint aktuálních právních dokumentů (#179): mobil a web z něj vezmou souhlasy, texty
 * obrazovky registrace a informaci o zpracování údajů. Otisk test počítá sám z obsahu,
 * který endpoint vrátil, a ze souboru znění; opsaný otisk v testu není.
 */

it('vrátí bez přihlášení aktuální souhlasy, texty registrace a informaci o údajích podle kontraktu', function () {
    $response = $this->getJson('/api/legal-documents');

    $response->assertOk();
    Kontrakt::odpovida($response, 'GET', '/legal-documents');
    expect(array_column($response->json('consents'), 'name'))->toBe(app(Consents::class)->names())
        ->and($response->json('registration_texts.name'))->toBe(app(RegistrationScreen::class)->name())
        ->and(array_column($response->json('documents'), 'name'))->toBe(['privacy_notice']);
});

it('každý dokument má verzi, jazyk a znění ze souboru a otisk, který si klient ověří z obsahu', function () {
    $response = $this->getJson('/api/legal-documents')->assertOk();
    $returned = [...$response->json('consents'), $response->json('registration_texts'), ...$response->json('documents')];

    expect(array_column($returned, 'name'))->toEqualCanonicalizing(app(LegalDocuments::class)->names());

    foreach ($returned as $document) {
        $file = app(LegalDocuments::class)->get($document['name'])->current()->relativeTo(base_path());

        expect($document['version'])->toMatch('/^'.LegalText::VERSION_PATTERN.'$/')
            ->and($document['language'])->toBe('cs')
            ->and($document['content'])->toBe(file_get_contents(base_path($file)))
            ->and($document['hash'])->toBe(hash('sha256', $document['content']));
    }
});

it('registrace přijme souhlasy přesně tak, jak je endpoint vrátil', function () {
    $documents = $this->getJson('/api/legal-documents')->assertOk();
    $phone = SignIns::freshPhone();
    SignIns::requestCode($this, $phone)->assertStatus(202);

    $this->postJson('/api/auth/phone', [
        'phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device(),
        'consents' => array_map(fn (array $consent) => array_intersect_key($consent, array_flip(['name', 'version', 'hash'])), $documents->json('consents')),
        'registration_texts' => array_intersect_key($documents->json('registration_texts'), array_flip(['version', 'hash'])),
    ])->assertCreated();
});

it('nový registrovaný dokument endpoint ukáže mezi dokumenty bez změny jádra', function () {
    $directory = sys_get_temp_dir().'/legal-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents("{$directory}/2026-11-03.1.cs.md", "# Zkušební dokument\n");
    $extra = new class($directory) implements LegalDocument
    {
        public function __construct(private string $directory) {}

        public function name(): string
        {
            return 'test_document';
        }

        public function current(): LegalText
        {
            return LegalText::of($this->directory, '2026-11-03.1');
        }
    };
    $this->app->instance(LegalDocuments::class, new LegalDocuments([...app(LegalDocuments::class)->all(), $extra]));

    try {
        $response = $this->getJson('/api/legal-documents')->assertOk();

        expect(array_column($response->json('documents'), 'name'))->toBe(['privacy_notice', 'test_document'])
            ->and($response->json('documents.1.content'))->toBe("# Zkušební dokument\n");
    } finally {
        unlink("{$directory}/2026-11-03.1.cs.md");
        rmdir($directory);
    }
});
