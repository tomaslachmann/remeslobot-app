<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use Illuminate\Support\Collection;

/** Chyba: pole callable s odmítnutím předané kolekci. */
final class RejectsThroughCallableArray
{
    /** @param  Collection<int, string>  $items */
    public function check(Collection $items): void
    {
        $items->each([$this, 'reject']);
    }

    /** @throws Rejection */
    public function reject(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}
