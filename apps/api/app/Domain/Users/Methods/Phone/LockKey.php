<?php

namespace App\Domain\Users\Methods\Phone;

/**
 * Klíč zámku špatných kódů s vlastní politikou (rozhodnutí zakladatele v #13): kolik špatných
 * kódů v okně ho zamkne, na jak dlouho, jestli ho úspěch vynuluje a jestli jeho zámek
 * zneplatní poslaný kód. {@see CodeLocks} počítá všechny klíče stejně, podle druhu se nevětví.
 */
final readonly class LockKey
{
    public function __construct(
        public string $hash,
        public int $attempts,
        public int $windowSeconds,
        public int $lockSeconds,
        public bool $resetOnSuccess,
        public bool $invalidatesCode,
    ) {}
}
