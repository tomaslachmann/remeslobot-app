<?php

namespace App\Domain\People;

/**
 * Hledání lidí podle jména ve firmě z `CompanyContext::run()` pro čtení (parťák v rozhovoru
 * s řemeslníkem: „Kdy jsem byl u Malého?“, #219). Jméno, jak ho poslal model, se hledá jako část
 * zobrazovaného jména bez ohledu na velikost písmen; jazyku nerozumí (skloňování převede model).
 * Pro párování identity se nepoužívá, to dělá jen {@see PersonLookup} přesnou shodou.
 */
final readonly class PersonSearch
{
    /**
     * Nejvýš `$limit` lidí, jejichž jméno obsahuje `$name`, podle jména.
     *
     * @return list<Person>
     */
    public function byName(string $name, int $limit): array
    {
        $name = trim($name);

        if ($name === '') {
            return [];
        }

        return array_values(Person::query()
            ->whereRaw("display_name ilike ? escape '\\'", ['%'.addcslashes($name, '%_\\').'%'])
            ->orderBy('display_name')->orderBy('id')->limit($limit)->get()->all());
    }
}
