<?php

namespace App\Domain\Contacts\Classification;

use App\Support\Registry\Named;

/**
 * Jeden možný výsledek rozlišení kontaktu. Pravidla se vzájemně vylučují: pro každá fakta
 * přijme právě jedno, takže {@see ContactClassifier} nezávisí na pořadí registrace.
 *
 * @phpstan-type ContactFacts array{private: bool, unresolved: bool, known: bool, incomplete: bool}
 */
interface ClassificationRule extends Named
{
    /** @param ContactFacts $facts */
    public function accepts(array $facts): bool;
}
