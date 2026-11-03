<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;

final class RejectsBehindRejectingGate implements RejectingGate
{
    public function check(): void
    {
        throw new Rejection('closed', 'Zavřeno.');
    }
}
