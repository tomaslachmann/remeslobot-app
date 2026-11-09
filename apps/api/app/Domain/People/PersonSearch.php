<?php

namespace App\Domain\People;

use App\Support\Search\TextMatch;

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
     * Nejvýš `$limit` lidí, jejichž jméno nebo krátké jméno vyhovuje `$name`, od nejlepší shody, při shodě podle
     * jména, včetně identifikátorů: kandidáty se stejným jménem rozliší {@see Person::shownIdentifier()}.
     *
     * @return list<Person>
     */
    public function byName(string $name, int $limit): array
    {
        $name = trim($name);

        if ($name === '') {
            return [];
        }

        return array_values(TextMatch::apply(Person::query()->with('identifiers'), ['display_name', 'short_name'], $name)
            ->orderBy('display_name')->orderBy('id')->limit($limit)->get()->all());
    }
}
