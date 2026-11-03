<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;
use RuntimeException;

/** Chyba: `@throws \RuntimeException` PHPStanu stačí, ale Scramble z něj odmítnutí nevyčte. */
final class RejectsBehindWideThrows
{
    /** @throws RuntimeException */
    public function check(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}
