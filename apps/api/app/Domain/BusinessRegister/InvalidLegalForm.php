<?php

namespace App\Domain\BusinessRegister;

use App\Domain\Actions\Rejection;

/** Hodnota není kód právní formy ({@see LegalForm}). */
final class InvalidLegalForm extends Rejection
{
    public const string CODE = 'invalid_legal_form';

    public static function create(): self
    {
        return new self(self::CODE, 'Kód právní formy nemá tři číslice.');
    }
}
