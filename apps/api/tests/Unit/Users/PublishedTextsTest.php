<?php

use App\Domain\Users\LegalDocuments\LegalDocument;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\PublishedTexts;

/*
 * Záznam vydaných znění (#176) na dočasné složce: nové znění se zapíše, změněné, smazané
 * nebo chybějící aktuální znění se odmítne a záznam zůstane, jak byl.
 */

/** Dokument se zněními v `$root/doc/texts`, aktuální je `$version`. */
function legalDocumentIn(string $root, string $version): LegalDocument
{
    return new readonly class($root, $version) implements LegalDocument
    {
        public function __construct(private string $root, private string $version) {}

        public function name(): string
        {
            return 'doc';
        }

        public function current(): LegalText
        {
            return LegalText::of("{$this->root}/doc/texts", $this->version);
        }
    };
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/legal-texts-'.bin2hex(random_bytes(8));
    mkdir("{$this->root}/doc/texts", 0700, true);
    file_put_contents("{$this->root}/doc/texts/2026-11-03.1.cs.md", "Znění 1\n");
    $this->texts = new PublishedTexts("{$this->root}/published.json", $this->root);
});

afterEach(function () {
    array_map(unlink(...), [...glob("{$this->root}/doc/texts/*") ?: [], ...glob("{$this->root}/*.json") ?: []]);
    rmdir("{$this->root}/doc/texts");
    rmdir("{$this->root}/doc");
    rmdir($this->root);
});

it('zapíše otisk nového znění a další verzi přidá ke starým', function () {
    $first = $this->texts->record([legalDocumentIn($this->root, '2026-11-03.1')]);
    file_put_contents("{$this->root}/doc/texts/2026-11-04.1.cs.md", "Znění 2\n");
    $second = $this->texts->record([legalDocumentIn($this->root, '2026-11-04.1')]);

    expect($first)->toBe(['added' => ['doc/texts/2026-11-03.1.cs.md'], 'problems' => []])
        ->and($second)->toBe(['added' => ['doc/texts/2026-11-04.1.cs.md'], 'problems' => []])
        ->and($this->texts->recorded())->toBe([
            'doc/texts/2026-11-03.1.cs.md' => hash('sha256', "Znění 1\n"),
            'doc/texts/2026-11-04.1.cs.md' => hash('sha256', "Znění 2\n"),
        ]);
});

it('změněné vydané znění odmítne a nezapíše ani nové', function () {
    $this->texts->record([legalDocumentIn($this->root, '2026-11-03.1')]);
    file_put_contents("{$this->root}/doc/texts/2026-11-03.1.cs.md", "Znění 1 opravené\n");
    file_put_contents("{$this->root}/doc/texts/2026-11-04.1.cs.md", "Znění 2\n");

    expect($this->texts->record([legalDocumentIn($this->root, '2026-11-04.1')]))
        ->toBe(['added' => [], 'problems' => ['doc/texts/2026-11-03.1.cs.md: vydané znění se změnilo, změna textu je nová verze.']])
        ->and($this->texts->recorded())->toBe(['doc/texts/2026-11-03.1.cs.md' => hash('sha256', "Znění 1\n")]);
});

it('smazané vydané znění i chybějící aktuální znění odmítne', function () {
    $this->texts->record([legalDocumentIn($this->root, '2026-11-03.1')]);
    unlink("{$this->root}/doc/texts/2026-11-03.1.cs.md");

    expect($this->texts->record([legalDocumentIn($this->root, '2026-11-03.1')])['problems'])->toBe([
        'doc/texts/2026-11-03.1.cs.md: aktuální znění dokumentu doc chybí.',
        'doc/texts/2026-11-03.1.cs.md: vydané znění chybí, stará znění musí zůstat.',
    ]);
});

it('verze má tvar den a pořadí, jiný soubor ve složce znění je chyba', function (string $version) {
    expect(fn () => LegalText::of("{$this->root}/doc/texts", $version))->toThrow(LogicException::class, 'nemá tvar');
})->with(['2026-11', '2026-11-03', '2026-11-03.0', '2026-02-30.1', '26-11-03.1']);

it('ve složce znění smí být jen soubory <verze>.<jazyk>.md', function () {
    file_put_contents("{$this->root}/doc/texts/poznamky.md", "x\n");

    expect(fn () => LegalText::allIn("{$this->root}/doc/texts"))->toThrow(LogicException::class, 'poznamky.md');
});
