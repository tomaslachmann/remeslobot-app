<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use App\Support\Database\Transaction;

final class RejectsThroughTransaction
{
    /** @throws Rejection */
    public function check(): void
    {
        Transaction::run(fn () => throw new Rejection('closed', 'Zavřeno.'));
    }
}
