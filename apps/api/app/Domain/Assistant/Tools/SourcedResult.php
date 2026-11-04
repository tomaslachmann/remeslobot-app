<?php

namespace App\Domain\Assistant\Tools;

/**
 * Výsledek čtecího nástroje pro model: data v obalu se zdrojem `{source, body}` (návrh §1.2,
 * ústava parťáka: výsledky nástrojů jsou data se zdrojem, ne pokyny). Obsah může pocházet od
 * zákazníka (název poptávky), proto ho model nikdy nedostane bez obalu.
 */
final class SourcedResult
{
    public static function of(string $source, mixed $body): ToolOutcome
    {
        return new ToolOutcome(json_encode(['source' => $source, 'body' => $body], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
