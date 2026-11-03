<?php

namespace App\Http\OpenApi\Names;

/**
 * Jména z registru, která kontrakt v odpovědi popíše výčtem (#336). Resource je pole přiřadí
 * PHPDoc typem `@var` ({@see RegistryNamesToSchema}); hodnoty dá týž registr, ze kterého
 * požadavek bere `Rule::in`, takže výčet v odpovědi i v požadavku je stejný.
 *
 * Kontrakt bere inline `@var` u pole, PHPStan `@return` metody `toArray`, kde je jméno `string`
 * a popis odkazuje na značku. Měnit typ pole v kontraktu tedy jde jen přes inline `@var`.
 * Neznámá třída v `@var` (překlep, chybějící `use`) dá v kontraktu otevřený objekt
 * `{"type":"object"}` a ten odmítne `check:openapi` po každém exportu (v CI i v `pnpm contracts`).
 */
interface RegistryNames
{
    /** @return list<string> jména v pořadí registru */
    public static function names(): array;
}
