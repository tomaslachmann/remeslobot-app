<?php

namespace App\Domain\BusinessRegister;

use App\Domain\Actions\Rejection;

/**
 * Údaje z registru nejde převzít: subjekt v něm není, nebo registr neodpovídá. Obojí je cesta
 * dál (IČO znovu, nová živnost, údaje ručně), ne chyba serveru.
 */
final class RegisterRejected extends Rejection
{
    public const string NOT_FOUND = 'not_in_register';

    public const string UNAVAILABLE = 'register_unavailable';

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND, 'Registr subjekt s tímto IČO nevede.');
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE, 'Registr teď neodpovídá. Údaje jde zadat ručně nebo to zkusit později.');
    }
}
