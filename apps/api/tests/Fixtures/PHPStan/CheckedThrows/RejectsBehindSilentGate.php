<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;

/** Chyba: rozhraní odmítnutí nedeklaruje. */
final class RejectsBehindSilentGate implements SilentGate
{
    /** @throws Rejection */
    public function check(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}
