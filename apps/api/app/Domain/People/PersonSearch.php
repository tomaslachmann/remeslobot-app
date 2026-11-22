<?php

namespace App\Domain\People;

use App\Domain\People\Merge\PersonMerge;
use App\Support\Search\TextMatch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hledání lidí podle jména ve firmě z `CompanyContext::run()` pro čtení (parťák v rozhovoru
 * s řemeslníkem: „Kdy jsem byl u Malého?“, #219). Jméno, jak ho poslal model, se hledá jako část
 * zobrazovaného nebo krátkého jména bez ohledu na velikost písmen a diakritiku a s tolerancí
 * překlepu ({@see TextMatch}); jazyku nerozumí (skloňování převede model). Výsledek je jen
 * kandidát: k zápisu nestačí, určit člověka jistě musí volající.
 * Pro párování identity se nepoužívá, to dělá jen {@see PersonLookup} přesnou shodou.
 */
final readonly class PersonSearch
{
    /**
     * Sloupce, ve kterých se člověk hledá podle jména. Každý má index z migrace `add_text_search`.
     *
     * @var non-empty-list<string>
     */
    public const array COLUMNS = ['display_name', 'short_name'];

    /**
     * Nejvýš `$limit` lidí, jejichž jméno nebo krátké jméno vyhovuje `$name`, od nejlepší shody, při shodě podle
     * jména, včetně identifikátorů: kandidáty se stejným jménem rozliší {@see Person::shownIdentifier()}. Sloučený
     * člověk mezi nimi není, jeho záznam je jen přesměrování ({@see PersonMerge::withoutMerged()}, #1113).
     *
     * @return list<Person>
     */
    public function byName(string $name, int $limit): array
    {
        $name = trim($name);

        if ($name === '') {
            return [];
        }

        return array_values($this->among(PersonMerge::withoutMerged(Person::query()->with('identifiers')), $name)->limit($limit)->get()->all());
    }

    /**
     * Zúží dotaz na lidi, jejichž jméno nebo krátké jméno vyhovuje `$name`, a seřadí je od
     * nejlepší shody, při shodě podle jména. Jediné místo se sloupci a řazením hledání lidí:
     * stojí na něm {@see byName()} i druh záznamu šuplíku `people`, který hledá nad vlastním
     * dotazem. Prázdné jméno nevyhovuje nikomu.
     *
     * @param  Builder<Person>  $people
     * @return Builder<Person>
     */
    public function among(Builder $people, string $name): Builder
    {
        return TextMatch::apply($people, self::COLUMNS, $name)->orderBy('display_name')->orderBy('id');
    }
}
