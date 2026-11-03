<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use Closure;
use Illuminate\Support\Collection;

/**
 * Chyba dvakrát: `Closure::fromCallable` callable jen zabalí (zavolá ho až někdo později)
 * a zabalenou closure s odmítnutím dostane kolekce.
 */
final class RejectsThroughFromCallable
{
    /** @param  Collection<int, string>  $items */
    public function check(Collection $items): void
    {
        $reject = Closure::fromCallable([$this, 'reject']);
        $items->map($reject);
    }

    /** @throws Rejection */
    public function reject(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}
