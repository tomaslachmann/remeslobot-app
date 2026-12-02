<?php

namespace Tests\Support\Ci;

/**
 * Změněné řádky souborů z výstupu `git diff --unified=0`: přidané i odebrané řádky každého souboru jako jeden
 * text, bez značek `+` a `-`. Cesty jsou od kořene repa jako v `--name-only`; smazaný soubor má cestu z `a/`.
 */
final class ChangedLines
{
    /** @return array<string, string> cesta => změněné řádky oddělené novým řádkem */
    public static function of(string $diff): array
    {
        $lines = [];
        $path = null;
        foreach (explode("\n", $diff) as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                $path = null;
            } elseif (str_starts_with($line, '--- a/')) {
                $path = substr($line, 6);
            } elseif (str_starts_with($line, '+++ b/')) {
                $path = substr($line, 6);
            } elseif ($path !== null && in_array($line[0] ?? '', ['+', '-'], true) && ! str_starts_with($line, '+++ ') && ! str_starts_with($line, '--- ')) {
                $lines[$path] = (isset($lines[$path]) ? $lines[$path]."\n" : '').substr($line, 1);
            }
        }

        return $lines;
    }

    /** Změněné řádky bez řádků, které jsou celé komentář (`//`, `#`, `/*`, `*`) nebo prázdné. */
    public static function code(string $lines): string
    {
        return implode("\n", array_filter(explode("\n", $lines), function (string $line) {
            $line = trim($line);

            return $line !== '' && ! str_starts_with($line, '//') && ! str_starts_with($line, '#') && ! str_starts_with($line, '/*') && ! str_starts_with($line, '*');
        }));
    }
}
