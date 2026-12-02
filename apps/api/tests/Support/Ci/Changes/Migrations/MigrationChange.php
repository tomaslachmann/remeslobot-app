<?php

namespace Tests\Support\Ci\Changes\Migrations;

use Illuminate\Support\Str;
use Tests\Support\Ci\ChangedLines;
use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\ImportGraph;

/**
 * Migrace: tabulky ze změněných řádků (Schema builder i SQL) a kód, který s nimi pracuje: řetězec s jménem
 * tabulky (`DB::table('costs')`, SQL) nebo model, jehož výchozí tabulka to je (`Cost` → `costs`). Migrace bez
 * rozpoznané tabulky (funkce, role) pustí celou sadu, změna jen v komentáři nic.
 */
final class MigrationChange implements ChangeRule
{
    private const array TABLE_PATTERNS = [
        "/Schema::\\w+\\(\\s*'(\\w+)'/",
        '/\b(?:create|alter|drop)\s+table\s+(?:if\s+(?:not\s+)?exists\s+)?(?:only\s+)?(?:public\.)?"?(\w+)/i',
        '/\bon\s+(?:public\.)?"?(\w+)"?\s+(?:for|using|to|\()/i',
        '/\breferences\s+(?:public\.)?"?(\w+)/i',
    ];

    public function covers(string $path): bool
    {
        return str_starts_with($path, self::API.'database/migrations/');
    }

    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array
    {
        if ($lines !== null && ChangedLines::code($lines) === '') {
            return [];
        }
        $tables = $lines === null ? [] : self::tables(ChangedLines::code($lines));
        if ($tables === []) {
            return null;
        }
        $mentioning = $graph->withString(fn (string $string) => array_any($tables, fn (string $table) => preg_match('/\b'.preg_quote($table, '/').'\b/', $string) === 1));
        $models = $graph->declaring(fn (string $class) => in_array(Str::snake(Str::pluralStudly($class)), $tables, true));

        return array_values(array_unique([...$mentioning, ...array_filter($models, fn (string $file) => str_starts_with($file, 'app/'))]));
    }

    /** @return list<string> */
    private static function tables(string $lines): array
    {
        $tables = [];
        foreach (self::TABLE_PATTERNS as $pattern) {
            preg_match_all($pattern, $lines, $found);
            array_push($tables, ...array_map(strtolower(...), $found[1]));
        }

        return array_values(array_unique($tables));
    }
}
