<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Actions\Rejection;

/**
 * Kontrola tvaru obsahu a odpovědi návrhu, společná modulům druhů. Hlídá jen strukturu
 * (pole, typ, výčet); textu nerozumí (CLAUDE.md, ADR 0041).
 */
final class PayloadFields
{
    /**
     * Pole jsou jen tato (povinná i nepovinná), nic navíc.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $required
     * @param  list<string>  $optional
     */
    public static function only(array $data, array $required, array $optional, string $code): void
    {
        $unknown = array_diff(array_keys($data), $required, $optional);
        $missing = array_diff($required, array_keys($data));

        if ($unknown !== [] || $missing !== []) {
            throw new Rejection($code, sprintf('Navíc [%s], chybí [%s].', implode(', ', $unknown), implode(', ', $missing)));
        }
    }

    /**
     * Neprázdný text.
     *
     * @param  array<string, mixed>  $data
     */
    public static function text(array $data, string $field, string $code): string
    {
        $value = $data[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : throw new Rejection($code, "Pole {$field} musí být neprázdný text.");
    }

    /**
     * Seznam různých neprázdných textů.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public static function texts(array $data, string $field, string $code): array
    {
        $value = $data[$field] ?? null;

        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            throw new Rejection($code, "Pole {$field} musí být neprázdný seznam.");
        }

        $texts = array_map(fn (mixed $item) => self::text([$field => $item], $field, $code), $value);

        return count(array_unique($texts)) === count($texts) ? $texts : throw new Rejection($code, "Pole {$field} se opakuje.");
    }

    /**
     * Jedna z hodnot výčtu.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $allowed
     */
    public static function oneOf(array $data, string $field, array $allowed, string $code): string
    {
        $value = $data[$field] ?? null;

        return is_string($value) && in_array($value, $allowed, true) ? $value : throw new Rejection($code, "Pole {$field} musí být jedna z hodnot [".implode(', ', $allowed).'].');
    }

    /**
     * JSON objekt (asociativní pole, i prázdné).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function object(array $data, string $field, string $code): array
    {
        $value = $data[$field] ?? null;

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new Rejection($code, "Pole {$field} musí být objekt.");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}
