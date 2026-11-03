<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use App\Domain\Actions\Rejection;

interface RejectingGate
{
    /** @throws Rejection */
    public function check(): void;
}
