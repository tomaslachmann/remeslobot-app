<?php

namespace App\Domain\Proposals\Internal;

use App\Support\Json\CanonicalJson;

/**
 * Otisk obsahu návrhu: SHA-256 (malá hex) kanonického JSON podle RFC 8785 ({@see CanonicalJson}).
 * Nezávisí na pořadí klíčů, ve kterém obsah přišel, ani na tom, jak ho uloží `jsonb`, a telefon
 * ho spočítá stejně (vektory v `packages/contracts/signatures`). Na otisk se váže podpis
 * zařízení (ADR 0038).
 */
final class PayloadHash
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function of(array $payload): string
    {
        return hash('sha256', CanonicalJson::encode($payload));
    }
}
