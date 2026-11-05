<?php

namespace App\Domain\People;

/**
 * Hledání lidí podle jména ve firmě z `CompanyContext::run()` pro čtení (parťák v rozhovoru
 * s řemeslníkem: „Kdy jsem byl u Malého?“, #219). Jméno, jak ho poslal model, se hledá jako část
 * zobrazovaného nebo krátkého jména bez ohledu na velikost písmen; jazyku nerozumí (skloňování
 * převede model). Výsledek je jen kandidát: k zápisu nestačí, určit člověka jistě musí volající.
 * Pro párování identity se nepoužívá, to dělá jen {@see PersonLookup} přesnou shodou.
 */
final readonly class PersonSearch
{
    /**
     * Nejvýš `$limit` lidí, jejichž jméno nebo krátké jméno obsahuje `$name`, podle jména, včetně
     * identifikátorů: kandidáty se stejným jménem rozliší {@see Person::shownIdentifier()}.
     *
     * @return list<Person>
     */
    public function byName(string $name, int $limit): array
    {
        $name = trim($name);

        if ($name === '') {
            return [];
        }

        $pattern = '%'.addcslashes($name, '%_\\').'%';

        return array_values(Person::query()
            ->with('identifiers')
            ->whereRaw("(display_name ilike ? escape '\\' or short_name ilike ? escape '\\')", [$pattern, $pattern])
            ->orderBy('display_name')->orderBy('id')->limit($limit)->get()->all());
    }
}
