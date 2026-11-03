<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;

/** Invokovatelný objekt, jehož `__invoke` odmítnutí deklaruje. */
final class InvokableRejecter
{
    /** @throws Rejection */
    public function __invoke(): never
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}
