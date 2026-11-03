<?php

namespace App\Domain\BusinessRegister;

use App\Domain\Actions\Rejection;

/**
 * Údaje z registru nejde převzít: subjekt v něm není, zanikl, nebo registr neodpovídá. Vždy je cesta
 * dál (IČO znovu, nová živnost, údaje ručně), ne chyba serveru.
 */
final class RegisterRejected extends Rejection
{
    public const string NOT_FOUND = 'not_in_register';

    public const string UNAVAILABLE = 'register_unavailable';

    public const string CEASED = 'business_ceased';

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND, 'Registr subjekt s tímto IČO nevede.');
    }

    /** Zaniklý subjekt jde ve výsledcích vidět, převzít ho nejde (rozhodnutí zakladatele v #74). */
    public static function ceased(): self
    {
        return new self(self::CEASED, 'Subjekt v registru zanikl. Údaje jde zadat ručně.');
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE, 'Registr teď neodpovídá. Údaje jde zadat ručně nebo to zkusit později.');
    }
}
