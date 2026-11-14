<?php

namespace App\Domain\Actions\Internal;

use App\Domain\Actions\Result;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Příkaz nad cizím nebo neexistujícím agregátem (ADR 0038, rozhodnutí zakladatele, #756 A7): v záznamu
 * příkazu je odmítnutí s kódem {@see self::CODE} jako ostatní odmítnutí, navenek vždy 404
 * (`ModelNotFoundException`), i když se uložené odmítnutí přehrává. Cizí a neexistující ID vypadají
 * pod RLS stejně, záznam ani text existenci cizího agregátu neprozradí.
 */
final class MissingAggregate
{
    public const string CODE = 'not_found';

    public const string REASON = 'Záznam neexistuje nebo patří jiné firmě.';

    /**
     * Uložený výsledek k přehrání: odmítnutí {@see self::CODE} je zase 404, ne odmítnutí 422.
     */
    public static function replay(?Result $result): ?Result
    {
        return ($result?->data['code'] ?? null) === self::CODE ? throw new ModelNotFoundException : $result;
    }
}
