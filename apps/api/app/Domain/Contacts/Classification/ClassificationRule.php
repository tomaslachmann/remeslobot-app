<?php

namespace App\Domain\Contacts\Classification;

use App\Support\Registry\Named;

/** @phpstan-type ContactFacts array{private: bool, unresolved: bool, known: bool, incomplete: bool} */
interface ClassificationRule extends Named
{
    /** @param array{private: bool, unresolved: bool, known: bool, incomplete: bool} $facts */
    public function accepts(array $facts): bool;
}
