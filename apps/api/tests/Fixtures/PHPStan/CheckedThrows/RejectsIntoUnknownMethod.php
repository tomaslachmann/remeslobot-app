<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;

/** Chyba: parametr metody pravidlo nezná, a tak hlásí, místo aby odmítnutí potichu pustilo. */
final class RejectsIntoUnknownMethod
{
    public function check(object $target): void
    {
        $target->later(fn () => throw new Rejection('closed', 'Zavřeno.'));
    }
}
