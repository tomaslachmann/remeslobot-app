<?php

namespace App\Domain\Users\LegalDocuments;

use LogicException;

/**
 * Záznam vydaných znění (`published.json`): otisk každého znění podle cesty v repu. Zapisuje
 * ho jen příkaz `legal-texts:record`, nikdo ho nepíše ručně. Vydané znění se nemění a nemaže:
 * test přepočítá otisky ze souborů a porovná je se záznamem, takže změna textu bez nové
 * verze neprojde (#176).
 *
 * Moje rozhodnutí (implementace): záznam je soubor v repu vedle kódu (jako zámek závislostí),
 * aby šlo poznat změnu už vydaného znění bez databáze a bez historie gitu.
 */
final readonly class PublishedTexts
{
    /**
     * @param  string  $file  soubor se záznamem
     * @param  string  $root  kořen, vůči kterému se zapisují cesty znění
     */
    public function __construct(
        private string $file,
        private string $root,
    ) {}

    public static function inRepository(): self
    {
        return new self(__DIR__.'/published.json', base_path());
    }

    /**
     * @return array<string, string> otisk podle cesty znění vůči kořeni
     */
    public function recorded(): array
    {
        if (! is_file($this->file)) {
            return [];
        }

        $recorded = json_decode((string) file_get_contents($this->file), true, flags: JSON_THROW_ON_ERROR);
        $valid = is_array($recorded) && array_filter($recorded, fn ($hash, $path) => ! is_string($path) || ! is_string($hash), ARRAY_FILTER_USE_BOTH) === [];

        /** @var array<string, string> $recorded */
        return $valid ? $recorded : throw new LogicException("Záznam znění {$this->file} není objekt cest a otisků.");
    }

    /**
     * Zapíše otisky znění, která v záznamu ještě nejsou. Když se vydané znění změnilo nebo
     * zmizelo, nebo dokumentu chybí aktuální znění, nezapíše nic a vrátí problémy.
     *
     * @param  iterable<LegalDocument>  $documents
     * @return array{added: list<string>, problems: list<string>}
     */
    public function record(iterable $documents): array
    {
        $recorded = $this->recorded();
        $found = [];
        $problems = [];

        foreach ($documents as $document) {
            $current = $document->current();

            if (! is_file($current->path)) {
                $problems[] = "{$this->relative($current->path)}: aktuální znění dokumentu {$document->name()} chybí.";
            }

            foreach (LegalText::allIn($current->directory()) as $text) {
                $found[$this->relative($text->path)] = $text->hash();
            }
        }

        foreach ($recorded as $path => $hash) {
            $problems = [...$problems, ...match ($found[$path] ?? null) {
                null => ["{$path}: vydané znění chybí, stará znění musí zůstat."],
                $hash => [],
                default => ["{$path}: vydané znění se změnilo, změna textu je nová verze."],
            }];
        }

        $added = array_diff_key($found, $recorded);

        if ($problems === [] && $added !== []) {
            $all = [...$recorded, ...$added];
            ksort($all);
            file_put_contents($this->file, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        }

        return ['added' => $problems === [] ? array_keys($added) : [], 'problems' => $problems];
    }

    private function relative(string $path): string
    {
        $prefix = rtrim($this->root, '/').'/';

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : throw new LogicException("Znění {$path} není pod {$this->root}.");
    }
}
