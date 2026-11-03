<?php

namespace App\Http\OpenApi\Names;

/**
 * Jména z registru, která kontrakt v odpovědi popíše výčtem (#336). Resource je pole přiřadí
 * PHPDoc typem `@var` ({@see RegistryNamesToSchema}); hodnoty dá týž registr, ze kterého
 * požadavek bere `Rule::in`, takže výčet v odpovědi i v požadavku je stejný.
 */
interface RegistryNames
{
    /** @return list<string> jména v pořadí registru */
    public static function names(): array;
}
