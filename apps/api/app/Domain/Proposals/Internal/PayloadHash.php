<?php

namespace App\Domain\Proposals\Internal;

/**
 * Otisk obsahu návrhu: SHA-256 kanonického JSON (klíče objektů seřazené, čeština a lomítka
 * beze změny). Nezávisí na pořadí klíčů, ve kterém obsah přišel, ani na tom, jak ho uloží
 * `jsonb`. Na otisk se váže podpis zařízení (ADR 0038).
 */
final class PayloadHash
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function of(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonical(...), $value);
        }

        ksort($value, SORT_STRING);

        return (object) array_map(self::canonical(...), $value);
    }
}
