<?php

namespace App\Domain\Crystallization\Output;

use UnexpectedValueException;

/**
 * Typované čtení výstupu modelu, který už prošel strict schématem v portu. Pole jiného typu
 * je chyba schématu nebo portu, ne modelu, a hází se (`UnexpectedValueException`).
 */
final class OutputFields
{
    /** @param  array<mixed>  $data */
    public static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : throw self::invalid($key, 'řetězec');
    }

    /** @param  array<mixed>  $data */
    public static function int(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : throw self::invalid($key, 'celé číslo');
    }

    /**
     * @param  array<mixed>  $data
     * @return list<string>
     */
    public static function strings(array $data, string $key): array
    {
        return array_map(
            fn (mixed $item) => is_string($item) ? $item : throw self::invalid($key, 'seznam textů'),
            self::list($data, $key),
        );
    }

    /**
     * Seznam objektů; chybějící klíč je prázdný seznam (pole, které schéma druhu nemá).
     *
     * @param  array<mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function objects(array $data, string $key): array
    {
        return array_map(fn (mixed $item) => self::asObject($item, $key), self::list($data, $key));
    }

    /**
     * Objekt, nebo `null` u nullable pole.
     *
     * @param  array<mixed>  $data
     * @return array<string, mixed>|null
     */
    public static function nullableObject(array $data, string $key): ?array
    {
        $value = $data[$key] ?? null;

        return $value === null ? null : self::asObject($value, $key);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    public static function object(array $data, string $key): array
    {
        return self::asObject($data[$key] ?? null, $key);
    }

    /**
     * @param  array<mixed>  $data
     * @return list<mixed>
     */
    private static function list(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return is_array($value) && array_is_list($value) ? $value : throw self::invalid($key, 'seznam');
    }

    /** @return array<string, mixed> */
    private static function asObject(mixed $value, string $key): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::invalid($key, 'objekt');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function invalid(string $key, string $expected): UnexpectedValueException
    {
        return new UnexpectedValueException("Výstup modelu má v `{$key}` jiný typ než {$expected}; prošel schématem?");
    }
}
