<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Tools\Outcome\ToolHandover;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Drawer\Records\OfferedRecords;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;

/**
 * Výsledek čtecího nástroje pro model: data v obalu se zdrojem `{source, body}` (návrh §1.2,
 * ústava parťáka: výsledky nástrojů jsou data se zdrojem, ne pokyny). Obsah může pocházet od
 * zákazníka (název poptávky), proto ho model nikdy nedostane bez obalu. Čtení pro řemeslníka
 * k výsledku přidá blok, který mu režim podá (`ToolOutcome::$handover->block`). Výpis záznamů šuplíku
 * jde přes {@see page()}, hledání v nich přes {@see matches()}.
 */
final class SourcedResult
{
    /** Pro model, když je pokračovací stránka výpisu prázdná: předchozí stránky byly konec. */
    private const string NO_FURTHER = 'Dál už nic není: od minulé stránky se v šuplíku něco změnilo. '
        .'Víc, než co máš z předchozích stránek, ve výpisu není, a i to se mohlo změnit; když na tom záleží, vypiš si ho znovu od začátku.';

    public static function of(string $source, mixed $body, ?Block $block = null): ToolOutcome
    {
        return new ToolOutcome(
            json_encode(['source' => $source, 'body' => $body], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            handover: new ToolHandover(block: $block),
        );
    }

    /**
     * Stránka výpisu záznamů šuplíku (#843): řádky s adresou, počet všech záznamů dotazu a kurzor
     * další stránky. Spolu s {@see matches()} jediné místo, kde se čtení šuplíku pro model ořezává:
     * Bára nikdy nedostane celý seznam, jen stránku a větu, jak se dostat ke zbytku.
     *
     * Když se Báře některé záznamy dotazu nenabídly ({@see RecordPage::$hidden}, #297), výsledek to řekne
     * ({@see OfferedRecords::HIDDEN}): u prázdné stránky místo rady, že nic takového není.
     *
     * Jestli výpis pokračuje, říká jen kurzor: počet je za celý dotaz, ne za to, co zbývá, takže
     * poslední stránka (bez kurzoru) je konec výpisu, i když je na ní řádků míň než `count`.
     *
     * @param  string  $emptyHint  co zkusit jinak, když dotazu neodpovídá nic
     * @param  bool  $continued  stránka je pokračování (nástroj dostal kurzor): když je prázdná,
     *                           záznamy ubyly mezi stránkami, ne že v šuplíku nic není
     */
    public static function page(string $source, RecordPage $page, string $emptyHint, bool $continued = false): ToolOutcome
    {
        $hidden = OfferedRecords::notes($page->hidden);
        if ($page->items === []) {
            return self::of($source, ['items' => [], 'hint' => $continued ? self::NO_FURTHER : ($hidden[0] ?? $emptyHint)]);
        }

        $body = [...self::rows($page), ...($hidden === [] ? [] : ['hidden' => $hidden[0]])];

        if ($page->nextCursor !== null) {
            $body['next_cursor'] = $page->nextCursor;
            $body['more'] = 'Tohle není všechno. Další stránku dostaneš s next_cursor a stejnými filtry i řazením.';
        }

        return self::of($source, $body);
    }

    /**
     * Nejlepší shody hledání textem (#843): řádky s adresou a počet všech shod. Hledání kurzor
     * nemá; když je shod víc než řádků, ke zbytku vede užší dotaz.
     *
     * Když se nic nenašlo a některé záznamy se Báře nenabídly ({@see RecordPage::$hidden}, #297), za radu se přidá,
     * jak se k nim dostane ({@see OfferedRecords::SEARCHED}); rada sama zůstává (slovo jinak, přeskočené druhy).
     *
     * @param  string  $emptyHint  co zkusit jinak, když se nic nenašlo
     * @param  array<string, mixed>  $extra  co nástroj k výsledku přidá (počty po druzích, přeskočené druhy)
     */
    public static function matches(string $source, RecordPage $page, string $emptyHint, array $extra = []): ToolOutcome
    {
        if ($page->items === []) {
            return self::of($source, ['items' => [], 'hint' => $page->hidden > 0 ? $emptyHint.' '.OfferedRecords::SEARCHED : $emptyHint, ...$extra]);
        }

        $body = self::rows($page);
        $rest = $page->count - count($page->items);

        if ($rest > 0) {
            $body['more'] = "Dalších záznamů: {$rest}. Tady nejsou, zúž dotaz jménem, obdobím nebo druhem.";
        }

        return self::of($source, [...$body, ...$extra]);
    }

    /**
     * Řádky v pohledu pro model: bez toho, co druh dal jen aplikaci ke kreslení ({@see RecordRow::forModel()}).
     *
     * @return array{items: list<array<string, mixed>>, count: int}
     */
    private static function rows(RecordPage $page): array
    {
        return ['items' => array_map(fn (RecordRow $row) => $row->forModel(), $page->items), 'count' => $page->count];
    }
}
