<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Conversation\Blocks\Block;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;

/**
 * Výsledek čtecího nástroje pro model: data v obalu se zdrojem `{source, body}` (návrh §1.2,
 * ústava parťáka: výsledky nástrojů jsou data se zdrojem, ne pokyny). Obsah může pocházet od
 * zákazníka (název poptávky), proto ho model nikdy nedostane bez obalu. Čtení pro řemeslníka
 * k výsledku přidá blok, který mu režim podá ({@see ToolOutcome::$block}). Výpis záznamů šuplíku
 * jde přes {@see page()}.
 */
final class SourcedResult
{
    public static function of(string $source, mixed $body, ?Block $block = null): ToolOutcome
    {
        return new ToolOutcome(json_encode(['source' => $source, 'body' => $body], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), block: $block);
    }

    /**
     * Stránka záznamů šuplíku (#843): řádky s adresou, počet všech shod a co dál. Jediné místo,
     * kde se čtení šuplíku pro model ořezává: Bára nikdy nedostane celý seznam, jen stránku
     * a větu, jak se dostat ke zbytku. Stránka s kurzorem pokračuje kurzorem; stránka bez něj
     * (hledání textem) vede k užšímu dotazu. Prázdná stránka nese `$emptyHint`, co zkusit jinak.
     *
     * @param  array<string, mixed>  $extra  co nástroj k výsledku přidá (počty po druzích, přeskočené druhy)
     */
    public static function page(string $source, RecordPage $page, string $emptyHint, array $extra = []): ToolOutcome
    {
        if ($page->items === []) {
            return self::of($source, ['items' => [], 'hint' => $emptyHint, ...$extra]);
        }

        $body = ['items' => array_map(fn (RecordRow $row) => $row->toArray(), $page->items), 'count' => $page->count];
        $rest = $page->count - count($page->items);

        if ($page->nextCursor !== null) {
            $body['next_cursor'] = $page->nextCursor;
            $body['more'] = 'Tohle není všechno. Další stránku dostaneš s next_cursor a stejnými filtry i řazením.';
        } elseif ($rest > 0) {
            $body['more'] = "Dalších záznamů: {$rest}. Tady nejsou, zúž dotaz jménem, obdobím nebo druhem.";
        }

        return self::of($source, [...$body, ...$extra]);
    }
}
