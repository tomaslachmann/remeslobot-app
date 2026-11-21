<?php

namespace App\Domain\Contacts\Classification\Rules\Unknown;

use App\Domain\Contacts\Classification\ClassificationRule;

final class UnknownContact implements ClassificationRule
{
    public function name(): string
    {
        return 'unknown';
    }

    public function accepts(array $facts): bool
    {
        // Čeká na rozhodnutí, nebo neznámé číslo při omezeném či chybějícím přístupu.
        return ! $facts['private'] && ($facts['unresolved'] || (! $facts['known'] && $facts['incomplete']));
    }
}
