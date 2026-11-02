<?php

namespace App\Domain\Ai\Internal;

use InvalidArgumentException;
use stdClass;

/**
 * Čtení polí dekódovaného JSON objektu s kontrolou typu: kanonický záznam (kodek) i události
 * a odpovědi poskytovatele (překladače). Pole v jiném tvaru je chyba, ne tichá výchozí hodnota.
 */
final class JsonFields
{
    public static function string(stdClass $object, string $field): string
    {
        $value = $object->{$field} ?? null;

        return is_string($value) ? $value : throw self::invalid($field, $value);
    }

    /**
     * Řetězec, který smí chybět nebo být `null`.
     */
    public static function optionalString(stdClass $object, string $field): ?string
    {
        $value = $object->{$field} ?? null;

        return $value === null || is_string($value) ? $value : throw self::invalid($field, $value);
    }

    /**
     * Seznam hodnot bez kontroly typu položek; typ si rozhodne volající (např. zkratka řetězcem).
     *
     * @return list<mixed>
     */
    public static function values(stdClass $object, string $field): array
    {
        $value = $object->{$field} ?? null;

        if (! is_array($value) || ! array_is_list($value)) {
            throw self::invalid($field, $value);
        }

        return $value;
    }

    /**
     * Seznam řetězců.
     *
     * @return list<string>
     */
    public static function strings(stdClass $object, string $field): array
    {
        $value = $object->{$field} ?? null;

        if (! is_array($value) || ! array_is_list($value) || array_filter($value, fn ($item) => ! is_string($item)) !== []) {
            throw self::invalid($field, $value);
        }

        /** @var list<string> */
        return $value;
    }

    public static function int(stdClass $object, string $field): int
    {
        $value = $object->{$field} ?? null;

        return is_int($value) ? $value : throw self::invalid($field, $value);
    }

    /**
     * Celé číslo, které smí chybět nebo být `null`.
     */
    public static function optionalInt(stdClass $object, string $field): ?int
    {
        $value = $object->{$field} ?? null;

        return $value === null || is_int($value) ? $value : throw self::invalid($field, $value);
    }

    public static function bool(stdClass $object, string $field): bool
    {
        $value = $object->{$field} ?? null;

        return is_bool($value) ? $value : throw self::invalid($field, $value);
    }

    public static function object(stdClass $object, string $field): stdClass
    {
        $value = $object->{$field} ?? null;

        return $value instanceof stdClass ? $value : throw self::invalid($field, $value);
    }

    /**
     * Objekt, který smí chybět nebo být `null`.
     */
    public static function optionalObject(stdClass $object, string $field): ?stdClass
    {
        $value = $object->{$field} ?? null;

        return $value === null || $value instanceof stdClass ? $value : throw self::invalid($field, $value);
    }

    /**
     * Seznam objektů.
     *
     * @return list<stdClass>
     */
    public static function objects(stdClass $object, string $field): array
    {
        $value = $object->{$field} ?? null;

        if (! is_array($value) || ! array_is_list($value) || array_filter($value, fn ($item) => ! $item instanceof stdClass) !== []) {
            throw self::invalid($field, $value);
        }

        /** @var list<stdClass> */
        return $value;
    }

    private static function invalid(string $field, mixed $value): InvalidArgumentException
    {
        return new InvalidArgumentException('Pole `'.$field.'` chybí nebo má špatný tvar ('.get_debug_type($value).').');
    }
}
