<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use App\Support\Database\Transaction;

/** Chyba: closure pomocníka se volá hned, odmítnutí z ní tedy patří do `@throws` metody. */
final class RejectsInImmediateClosure
{
    public function check(): void
    {
        Transaction::run(fn () => throw new Rejection('closed', 'Zavřeno.'));
    }
}
