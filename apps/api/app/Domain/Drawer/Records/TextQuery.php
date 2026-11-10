<?php

namespace App\Domain\Drawer\Records;

use App\Support\Search\TextMatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Text, kterým se v druhu záznamu hledá. Do dotazu jde jen přes {@see TextMatch} (#841): druh
 * řekne sloupce, shodu a řazení podle ní dělá {@see apply()}. Jazyku nerozumí, tvar slova
 * převádí model.
 */
final readonly class TextQuery
{
    public string $text;

    public function __construct(string $text)
    {
        $this->text = trim(mb_substr(trim($text), 0, TextMatch::MAX_LENGTH));
    }

    /**
     * Zúží dotaz na řádky, kde text odpovídá aspoň jednomu sloupci nebo sloupci záznamu ve
     * vztahu, od nejlepší shody.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  non-empty-list<string>  $columns  sloupce podle kódu druhu ({@see TextMatch::apply()})
     * @param  array<string, non-empty-list<string>>  $related  vztah modelu => sloupce jeho záznamů ({@see TextMatch::apply()})
     * @return Builder<TModel>
     */
    public function apply(Builder $query, array $columns, array $related = []): Builder
    {
        return TextMatch::apply($query, $columns, $this->text, $related);
    }
}
