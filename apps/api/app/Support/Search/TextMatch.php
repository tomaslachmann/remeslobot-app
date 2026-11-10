<?php

namespace App\Support\Search;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Jediné místo pro shodu textu v Postgresu (#841, ADR 0041): hledání lidí, zakázek i volného
 * textu stojí na tomhle modulu. Žádné porozumění jazyku: diakritiku zahodí `f_unaccent`, překlep
 * zachytí trigramy, víc slov v libovolném pořadí `tsvector('simple')`. Skloňování převádí model
 * (posílá 1. pád), kód pády nepřevádí ani nevybírá slova.
 *
 * Sloupec se hledá ve výrazu `f_unaccent(lower(sloupec))`, přesně jak jsou postavené GIN indexy
 * z migrace `add_text_search`. Řádek vyhovuje, když platí aspoň jedno:
 *  - dotaz je částí textu (`like`, jako dřívější `ilike`, jen bez ohledu na diakritiku),
 *  - `word_similarity` dotazu k textu dosáhne {@see self::WORD_SIMILARITY_THRESHOLD},
 *  - všechna slova dotazu jsou v textu (`plainto_tsquery`), a to v libovolném pořadí.
 *
 * Skóre řadí: jistá shoda (část textu, všechna slova) má 1, jinak je to `word_similarity`, takže
 * u jistých shod rozhoduje další řazení volajícího jako dřív.
 *
 * Řádek jde najít i podle textu záznamu ve vztahu (zakázka podle jména zákazníka, #906): shoda
 * i skóre jsou stejné, jen se počítají v poddotazu přes vztah modelu a bere se nejlepší z nich.
 * Dotaz, který si druhou tabulku už sám připojuje joinem (návštěvy), hledá v jejím sloupci
 * s tabulkou v názvu (`persons.display_name`); `$related` je pro dotaz bez joinu.
 */
final class TextMatch
{
    /**
     * Práh `word_similarity` (0 až 1), od kterého je text shoda. Ověřený na fixtuře českých jmen
     * v `TextMatchTest`: nižší práh pouští falešné shody (jiné jméno se stejným začátkem),
     * vyšší zahodí překlep „Svobda“ proti „Svoboda“. Mění se jen tady a jen s tím testem.
     */
    public const float WORD_SIMILARITY_THRESHOLD = 0.55;

    /** Nejdelší dotaz v znacích, stejná mez jako `maxLength` ve schématu nástrojů; delší se ořízne. */
    public const int MAX_LENGTH = 120;

    /** Nejvíc slov dotazu, která se posuzují po jednom; další se v podobnosti nezohlední. */
    private const int MAX_WORDS = 8;

    /**
     * Zúží dotaz na řádky, kde aspoň jeden ze `$columns` nebo sloupec záznamu ve vztahu
     * z `$related` vyhovuje `$text`, a seřadí je podle skóre sestupně (další řazení volajícího
     * se přidá za něj). Prázdný dotaz nevyhovuje nic, dotaz delší než {@see self::MAX_LENGTH}
     * se ořízne.
     *
     * Index: GIN indexy z migrace `add_text_search` zatím slouží jen části `like`. Podmínka je
     * `or` s `word_similarity()`, který index nepoužije, takže dotaz čte řádky firmy po jednom;
     * pro pilot to stačí (TODO(#119): výkon až s velkými firmami).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  non-empty-list<string>  $columns  sloupce podle kódu, nikdy vstup uživatele; každý musí mít index z migrace `add_text_search` ve výrazu `f_unaccent(lower(sloupec))`, jinak hledání čte celou tabulku
     * @param  array<string, non-empty-list<string>>  $related  vztah modelu dotazu => sloupce jeho záznamů, obojí podle kódu; čte se poddotazem na řádek, takže platí i hranice firmy (RLS) a rozsahy modelu ve vztahu
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, array $columns, string $text, array $related = []): Builder
    {
        $text = trim(mb_substr(trim($text), 0, self::MAX_LENGTH));

        if ($text === '') {
            return $query->whereRaw('false');
        }

        $conditions = [];
        $scores = [];
        $bindings = [];

        foreach ($columns as $column) {
            [$condition, $score, $columnBindings] = self::forColumn(self::column($column), $text);
            $conditions[] = $condition;
            $scores[] = $score;
            $bindings[] = $columnBindings;
        }
        foreach ($related as $relation => $relatedColumns) {
            [$score, $relationBindings] = self::forRelation($query, $relation, $relatedColumns, $text);
            // Jistá shoda má skóre 1, takže práh podobnosti nad skóre je táž podmínka jako u sloupce.
            $conditions[] = "{$score} >= ".self::WORD_SIMILARITY_THRESHOLD;
            $scores[] = $score;
            $bindings[] = $relationBindings;
        }

        // Podmínka i skóre čtou vazby ve stejném pořadí, proto táž řada vazeb pro obě.
        $bindings = array_merge(...$bindings);
        // Názvy sloupců jsou ověřené v `column()`, hodnoty jdou jen vazbami; PHPStan to nepozná.
        // @phpstan-ignore argument.type
        $query->whereRaw('('.implode(' or ', $conditions).')', $bindings);

        // @phpstan-ignore argument.type
        return $query->orderByRaw('greatest('.implode(', ', $scores).') desc', $bindings);
    }

    /**
     * Podmínka, skóre a vazby jednoho sloupce. Podobnost se bere po slovech dotazu (dělení na
     * mezerách, žádný rozbor jazyka): každé slovo musí být podobné nějaké části textu, jinak by
     * „kotel tekl“ chytil i text, kde je jen „kotel“.
     *
     * @return array{string, string, list<string>}
     */
    private static function forColumn(string $column, string $text): array
    {
        $normalized = "f_unaccent(lower({$column}))";
        $part = "{$normalized} like f_unaccent(lower(?)) escape '\\'";
        $words = "to_tsvector('simple', {$normalized}) @@ plainto_tsquery('simple', f_unaccent(lower(?)))";
        $sure = "{$part} or {$words}";
        $bindings = ['%'.addcslashes($text, '%_\\').'%', $text];

        $similarities = [];
        foreach (array_slice(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_WORDS) as $word) {
            $similarities[] = "word_similarity(f_unaccent(lower(?)), {$normalized})";
            $bindings[] = $word;
        }
        $similar = count($similarities) === 1 ? $similarities[0] : 'least('.implode(', ', $similarities).')';

        // Vazby podobnosti se opakují pro skóre, proto jsou za sebou: podmínka a pak skóre.
        return [
            "({$sure} or {$similar} >= ".self::WORD_SIMILARITY_THRESHOLD.')',
            "greatest(case when {$sure} then 1.0 else 0.0 end, {$similar})",
            $bindings,
        ];
    }

    /**
     * Skóre nejlepší shody mezi záznamy ve vztahu `$relation` a jeho vazby; řádek bez záznamu
     * ve vztahu má 0. Vazbu na řádek dotazu skládá vztah modelu sám, sloupce se v poddotazu
     * čtou z tabulky vztahu.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  non-empty-list<string>  $columns
     * @return array{string, list<mixed>}
     */
    private static function forRelation(Builder $query, string $relation, array $columns, string $text): array
    {
        $scores = [];
        $bindings = [];

        foreach ($columns as $column) {
            [, $score, $columnBindings] = self::forColumn(self::column($column), $text);
            $scores[] = $score;
            $bindings[] = $columnBindings;
        }

        $link = $query->getRelation($relation);
        $best = $link->getRelationExistenceQuery($link->getRelated()->newQuery(), $query)
            ->select([])
            // Názvy sloupců jsou ověřené v `column()`, hodnoty jdou jen vazbami; PHPStan to nepozná.
            // @phpstan-ignore argument.type
            ->selectRaw('max(greatest('.implode(', ', $scores).'))', array_merge(...$bindings));

        return ["coalesce(({$best->toSql()}), 0)", $best->getBindings()];
    }

    private static function column(string $column): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/', $column) !== 1) {
            throw new InvalidArgumentException("Neplatný název sloupce pro hledání: {$column}.");
        }

        return $column;
    }
}
