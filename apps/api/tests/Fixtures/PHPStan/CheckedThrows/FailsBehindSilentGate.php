<?php

namespace Tests\Fixtures\PHPStan\CheckedThrows;

use RuntimeException;

/** Nekontrolovaná výjimka rozhraní deklarovat nemusí. */
final class FailsBehindSilentGate implements SilentGate
{
    /** @throws RuntimeException */
    public function check(): void
    {
        throw new RuntimeException('Selhání.');
    }
}
