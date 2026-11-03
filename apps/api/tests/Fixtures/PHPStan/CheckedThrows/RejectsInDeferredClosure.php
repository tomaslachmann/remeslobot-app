<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use Illuminate\Database\ConnectionInterface;

/** Chyba: `transaction` z vendoru closure podle PHPStanu volá později, odmítnutí by se ztratilo. */
final class RejectsInDeferredClosure
{
    public function check(ConnectionInterface $database): void
    {
        $database->transaction(function (): void {
            throw new Rejection('closed', 'Zavřeno.');
        });
    }
}
