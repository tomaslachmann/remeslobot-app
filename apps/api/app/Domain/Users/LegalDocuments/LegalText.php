<?php

namespace App\Domain\Users\LegalDocuments;

use LogicException;

/**
 * Jedno znění právního dokumentu ({@see LegalDocument}) ve verzi a jazyce (#176). Znění je
 * v repu jako soubor `<verze>.<jazyk>.md` ve složce dokumentu; vydané znění se nemění, změna
 * textu je nová verze (rozhodnutí zakladatele v #163: „V repu po verzích“). Otisk SHA-256
 * počítá kód nad bajty souboru, nikdo ho nepíše ručně.
 *
 * Moje rozhodnutí (implementace): Markdown, jméno souboru `<verze>.<jazyk>.md` a otisk nad
 * surovými bajty souboru (stejné bajty dostane klient, takže si otisk může ověřit sám).
 */
final readonly class LegalText
{
    /** Verze „2026-11-03.1“: den vydání a pořadí v tom dni (rozhodnutí zakladatele v #163). */
    public const string VERSION_PATTERN = '\d{4}-\d{2}-\d{2}\.[1-9]\d*';

    /** Otisk znění ({@see hash()}): SHA-256, hex malými písmeny. */
    public const string HASH_PATTERN = '[0-9a-f]{64}';

    /** Jazyk znění; zatím jen čeština (#176). */
    public const string DEFAULT_LANGUAGE = 'cs';

    private const string FILE_PATTERN = '/^('.self::VERSION_PATTERN.')\.([a-z]{2})\.md$/';

    /**
     * @param  string  $path  absolutní cesta k souboru se zněním; ven nejde, do API ani do
     *                        dat patří jen verze, jazyk, otisk a obsah (cesta vůči repu viz
     *                        {@see relativeTo()})
     */
    private function __construct(
        public string $version,
        public string $language,
        private string $path,
    ) {}

    /**
     * Znění dané verze ve složce dokumentu. Chybná verze je chyba v kódu modulu.
     */
    public static function of(string $directory, string $version, string $language = self::DEFAULT_LANGUAGE): self
    {
        $file = "{$version}.{$language}.md";
        self::assertFileName($directory, $file);

        return new self($version, $language, "{$directory}/{$file}");
    }

    /**
     * Všechna znění ve složce, i stará (zůstávají dohledatelná). Jiný soubor ve složce je chyba.
     *
     * @return list<self> seřazené podle jména souboru
     */
    public static function allIn(string $directory): array
    {
        $texts = [];

        foreach (glob("{$directory}/*") ?: [] as $path) {
            $match = self::assertFileName($directory, basename($path));
            $texts[] = new self($match[1], $match[2], $path);
        }

        return $texts;
    }

    /**
     * Všechna znění téhož dokumentu včetně tohoto, i stará.
     *
     * @return list<self>
     */
    public function history(): array
    {
        return self::allIn(dirname($this->path));
    }

    /** Cesta k souboru se zněním vůči kořeni (repu), například pro záznam otisků. */
    public function relativeTo(string $root): string
    {
        $prefix = rtrim($root, '/').'/';

        return str_starts_with($this->path, $prefix) ? substr($this->path, strlen($prefix)) : throw new LogicException("Znění {$this->path} není pod {$root}.");
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }

    public function content(): string
    {
        $content = $this->exists() ? file_get_contents($this->path) : false;

        return is_string($content) ? $content : throw new LogicException("Znění {$this->path} chybí.");
    }

    /** Otisk znění: SHA-256 nad bajty souboru, hex malými písmeny. */
    public function hash(): string
    {
        return hash('sha256', $this->content());
    }

    /**
     * Klient ukázal právě toto znění: sedí verze i otisk (#177).
     *
     * Moje rozhodnutí (implementace): otisk se porovnává přesně, bez převodu velikosti písmen;
     * tvar otisku ({@see HASH_PATTERN}) hlídá už validace požadavku.
     */
    public function matches(TextReference $reference): bool
    {
        return $reference->version === $this->version && hash_equals($this->hash(), $reference->hash);
    }

    /**
     * Sloupce, kterými záznam u uživatele (přijetí souhlasu, zobrazení dokumentu) doloží toto
     * znění: verze, otisk a jazyk.
     *
     * @return array{version: string, content_hash: string, language: string}
     */
    public function columns(): array
    {
        return ['version' => $this->version, 'content_hash' => $this->hash(), 'language' => $this->language];
    }

    /**
     * Znění téhož dokumentu (aktuální i starší), které klient ukázal; `null`, když nesedí žádné
     * vydané. Na rozdíl od {@see matches()} přijme i starší verzi: uživatel mohl dokument
     * otevřít před vydáním nové (#178).
     */
    public function findShown(TextReference $reference): ?self
    {
        foreach ($this->history() as $text) {
            if ($text->matches($reference)) {
                return $text;
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: string} jméno souboru, verze, jazyk
     */
    private static function assertFileName(string $directory, string $file): array
    {
        if (preg_match(self::FILE_PATTERN, $file, $match) !== 1 || ! self::isDate(substr($match[1], 0, 10))) {
            throw new LogicException("Znění {$directory}/{$file} nemá tvar <verze>.<jazyk>.md s verzí jako 2026-11-03.1.");
        }

        return [$match[0], $match[1], $match[2]];
    }

    private static function isDate(string $date): bool
    {
        [$year, $month, $day] = array_map(intval(...), explode('-', $date));

        return checkdate($month, $day, $year);
    }
}
