<?php

namespace App\Domain\Evals\Cases;

use InvalidArgumentException;

/**
 * Kontroly tvaru polí eval případu (YAML). Chyba říká klíč a co v něm bylo; cestu k souboru
 * přidá {@see CaseLoader}. Případ se ověří celý při načtení, dřív než se zavolá model.
 */
final class Shape
{
    public static function string(mixed $value, string $key): string
    {
        return is_string($value) && trim($value) !== '' ? $value : throw self::invalid($key, $value, 'neprázdný řetězec');
    }

    public static function optionalString(mixed $value, string $key, string $default = ''): string
    {
        return $value === null ? $default : (is_string($value) ? $value : throw self::invalid($key, $value, 'řetězec'));
    }

    public static function bool(mixed $value, string $key, bool $default): bool
    {
        return $value === null ? $default : (is_bool($value) ? $value : throw self::invalid($key, $value, 'true nebo false'));
    }

    /** Celé číslo aspoň `$min`; chybějící = `$default`. */
    public static function int(mixed $value, string $key, int $min, ?int $default = null): ?int
    {
        if ($value === null) {
            return $default;
        }

        return is_int($value) && $value >= $min ? $value : throw self::invalid($key, $value, "celé číslo aspoň {$min}");
    }

    /**
     * @return list<mixed>
     */
    public static function list(mixed $value, string $key, bool $allowEmpty = true): array
    {
        if ($value === null && $allowEmpty) {
            return [];
        }
        if (! is_array($value) || ! array_is_list($value) || (! $allowEmpty && $value === [])) {
            throw self::invalid($key, $value, $allowEmpty ? 'seznam' : 'neprázdný seznam');
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    public static function strings(mixed $value, string $key): array
    {
        return array_map(fn (mixed $item) => self::string($item, $key), self::list($value, $key));
    }

    /**
     * Objekt s klíči jen z `$allowed` (překlep v názvu kontroly nesmí projít jako „nic nekontroluj“).
     *
     * @param  list<string>|null  $allowed  `null` = libovolné klíče
     * @return array<string, mixed>
     */
    public static function map(mixed $value, string $key, ?array $allowed = null): array
    {
        if ($value === null) {
            $value = [];
        }
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::invalid($key, $value, 'objekt');
        }
        /** @var array<string, mixed> $value */
        $unknown = $allowed === null ? [] : array_diff(array_keys($value), $allowed);

        if ($unknown !== []) {
            throw new InvalidArgumentException("`{$key}` má neznámé klíče: ".implode(', ', $unknown).'.');
        }

        return $value;
    }

    public static function invalid(string $key, mixed $value, string $expected): InvalidArgumentException
    {
        return new InvalidArgumentException("`{$key}` má být {$expected} (je ".get_debug_type($value).').');
    }
}
