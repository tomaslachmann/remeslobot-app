<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;

/** Chyba: odmítnutí chybí v `@throws`. */
final class RejectsWithoutThrows
{
    public function check(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}
