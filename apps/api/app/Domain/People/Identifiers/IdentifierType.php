<?php

namespace App\Domain\People\Identifiers;

use App\Domain\People\PeopleServiceProvider;
use App\Support\Registry\Named;

/**
 * Druh identifikátoru člověka (telefon, e-mail). Každý druh je modul v podsložce
 * `Identifiers` registrovaný pod {@see PeopleServiceProvider::IDENTIFIER_TYPES};
 * jádro modulu se podle druhu nevětví. Jméno je v `person_identifiers.type` a v událostech (`phone`).
 *
 * Jde o strukturované identifikátory, ne přirozený jazyk (CLAUDE.md, ADR 0041):
 * normalizace smí hodnotu jen převést na jeden zápis, nic nehádá.
 */
interface IdentifierType extends Named
{
    /**
     * Jeden zápis hodnoty, podle kterého se páruje přesnou shodou.
     *
     * @throws InvalidIdentifier hodnota není platný identifikátor tohoto druhu
     */
    public function normalize(string $value): string;

    /**
     * Zápis pro čtení člověkem z hodnoty, kterou vrátilo {@see self::normalize()}.
     */
    public function shown(string $normalized): string;
}
