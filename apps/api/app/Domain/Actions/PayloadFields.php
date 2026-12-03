<?php

namespace App\Domain\Actions;

use Illuminate\Support\Str;

/**
 * Kontrola tvaru vstupu příkazu (obsah a odpověď návrhu, vstup odloženého příkazu, obsah
 * záznamu rozhovoru), společná modulům variant všech modulů; neplatný tvar je {@see Rejection}.
 * Hlídá jen strukturu (pole, typ, výčet); textu nerozumí (CLAUDE.md, ADR 0041).
 */
final class PayloadFields
{
    /** Nejdelší zpráva řemeslníka parťákovi: odeslaná i napsaná jako odpověď na otázku (#703). */
    public const int MESSAGE_MAX_LENGTH = 10000;

    /**
     * Pole jsou jen tato (povinná i nepovinná), nic navíc.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $required
     * @param  list<string>  $optional
     *
     * @throws Rejection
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
     *
     * @throws Rejection
     */
    public static function text(array $data, string $field, string $code): string
    {
        $value = $data[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : throw new Rejection($code, "Pole {$field} musí být neprázdný text.");
    }

    /**
     * Neprázdný text zprávy řemeslníka, nejvýš {@see self::MESSAGE_MAX_LENGTH} znaků.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Rejection
     */
    public static function message(array $data, string $field, string $code): string
    {
        $text = self::text($data, $field, $code);

        return mb_strlen($text) <= self::MESSAGE_MAX_LENGTH ? $text : throw new Rejection($code, sprintf('Pole %s má nejvýš %d znaků.', $field, self::MESSAGE_MAX_LENGTH));
    }

    /**
     * Seznam neprázdných textů, ve výchozím stavu různých; `$distinct = false` připouští opakování (řádky přehledu).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     *
     * @throws Rejection
     */
    public static function texts(array $data, string $field, string $code, bool $distinct = true): array
    {
        $value = $data[$field] ?? null;

        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            throw new Rejection($code, "Pole {$field} musí být neprázdný seznam.");
        }

        $texts = array_map(fn (mixed $item) => self::text([$field => $item], $field, $code), $value);

        return ! $distinct || count(array_unique($texts)) === count($texts) ? $texts : throw new Rejection($code, "Pole {$field} se opakuje.");
    }

    /**
     * Jedna z hodnot výčtu.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $allowed
     *
     * @throws Rejection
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
     *
     * @throws Rejection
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

    /**
     * Text (i prázdný), nebo `null`; položka musí být přítomná.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Rejection
     */
    public static function nullableText(array $data, string $field, string $code): ?string
    {
        $value = $data[$field] ?? null;

        return is_string($value) || (array_key_exists($field, $data) && $value === null)
            ? $value
            : throw new Rejection($code, "Pole {$field} musí být text, nebo null.");
    }

    /**
     * Ano/ne.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Rejection
     */
    public static function flag(array $data, string $field, string $code): bool
    {
        $value = $data[$field] ?? null;

        return is_bool($value) ? $value : throw new Rejection($code, "Pole {$field} musí být true, nebo false.");
    }

    /**
     * Celé číslo od nuly.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Rejection
     */
    public static function count(array $data, string $field, string $code): int
    {
        $value = $data[$field] ?? null;

        return is_int($value) && $value >= 0 ? $value : throw new Rejection($code, "Pole {$field} musí být celé číslo od nuly.");
    }

    /**
     * Odkaz na záznam (UUID); s `$nullable` i `null`.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws Rejection
     */
    public static function id(array $data, string $field, string $code, bool $nullable = false): ?string
    {
        $value = $data[$field] ?? null;

        return ($nullable && $value === null) || (is_string($value) && Str::isUuid($value))
            ? $value
            : throw new Rejection($code, "Pole {$field} musí být UUID".($nullable ? ', nebo null.' : '.'));
    }
}
