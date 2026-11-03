<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use LogicException;

/** Nekontrolovaná výjimka rozhraní deklarovat nemusí. */
final class FailsBehindSilentGate implements SilentGate
{
    /** @throws LogicException */
    public function check(): void
    {
        throw new LogicException('Selhání.');
    }
}
