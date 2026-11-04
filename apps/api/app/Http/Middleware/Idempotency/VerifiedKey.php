<?php

namespace App\Http\Middleware\Idempotency;

use App\Http\Middleware\RequireIdempotencyKey;

/**
 * Klíč požadavku, který ověřilo middleware `idempotent` ({@see RequireIdempotencyKey}), a jestli
 * si ho kontroler vzal pro `Actions::run` (#414). Objekt sdílí požadavek i jeho kopie (form
 * request), takže middleware po kontroleru pozná, že klíč nikdo nepoužil.
 */
final class VerifiedKey
{
    private bool $taken = false;

    public function __construct(private readonly string $value) {}

    public function take(): string
    {
        $this->taken = true;

        return $this->value;
    }

    public function taken(): bool
    {
        return $this->taken;
    }
}
