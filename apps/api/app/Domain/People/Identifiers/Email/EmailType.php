<?php

namespace App\Domain\People\Identifiers\Email;

use App\Domain\People\Identifiers\IdentifierType;
use App\Domain\People\Identifiers\InvalidIdentifier;

/**
 * E-mailová adresa malými písmeny, bez okolních mezer (datový model §3).
 */
final class EmailType implements IdentifierType
{
    public function name(): string
    {
        return 'email';
    }

    public function normalize(string $value): string
    {
        $email = mb_strtolower(trim($value));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw InvalidIdentifier::of($this->name());
        }

        return $email;
    }

    public function shown(string $normalized): string
    {
        return $normalized;
    }
}
