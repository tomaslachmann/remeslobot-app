<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/** Chyba: closure z proměnné předaná kolekci a transakci. */
final class RejectsThroughStoredClosure
{
    /** @param  Collection<int, string>  $items */
    public function check(Collection $items, ConnectionInterface $database): void
    {
        $reject = function (): void {
            throw new Rejection('closed', 'Zavřeno.');
        };
        $items->each($reject);
        $database->transaction($reject);
    }
}
