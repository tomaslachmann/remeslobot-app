<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;

/** Chyba: rodič odmítnutí nedeklaruje. */
final class RejectsOverSilentBase extends SilentBase
{
    /** @throws Rejection */
    public function check(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}
