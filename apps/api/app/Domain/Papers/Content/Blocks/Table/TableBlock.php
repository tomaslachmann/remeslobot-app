<?php

namespace App\Domain\Papers\Content\Blocks\Table;

use App\Domain\Papers\Content\Blocks\PaperBlockType;

/** Tabulka: záhlaví sloupců a řádky buněk. Buňka je text, kód s čísly ani částkami v ní nepočítá. */
final readonly class TableBlock implements PaperBlockType
{
    public function name(): string
    {
        return 'table';
    }

    public function schema(): string
    {
        return <<<'JSON'
            {"type":"object","additionalProperties":false,"required":["columns","rows"],"properties":{"columns":{"type":"array","minItems":1,"maxItems":12,"items":{"type":"string","maxLength":200}},"rows":{"type":"array","minItems":1,"maxItems":500,"items":{"type":"array","items":{"type":"string","maxLength":1000}}}}}
            JSON;
    }

    public function violation(array $slots): ?string
    {
        $columns = is_array($slots['columns'] ?? null) ? count($slots['columns']) : 0;
        foreach (is_array($slots['rows'] ?? null) ? array_values($slots['rows']) : [] as $index => $row) {
            if (! is_array($row) || count($row) !== $columns) {
                return 'řádek '.($index + 1)." nemá tolik buněk, kolik má tabulka sloupců ({$columns})";
            }
        }

        return null;
    }

    public function normalized(array $slots): array
    {
        return $slots;
    }

    public function fileIds(array $slots): array
    {
        return [];
    }
}
