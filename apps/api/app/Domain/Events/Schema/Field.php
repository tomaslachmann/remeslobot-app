<?php

namespace App\Domain\Events\Schema;

use App\Support\Registry\Named;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use BackedEnum;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Pole payloadu události (ADR 0040). Volný text schéma vyjádřit nejde: payload nese jen
 * ID a fakta (číslo, ano/ne, hodnotu z pevného výčtu).
 */
final readonly class Field
{
    /**
     * @param  Closure(mixed): bool  $accepts
     * @param  bool  $reference  odkaz na záznam (UUID): osobní údaj v něm být nemůže, ať se pole jmenuje jakkoli
     */
    private function __construct(
        private Closure $accepts,
        public bool $reference = false,
    ) {}

    /** ID záznamu (UUID). */
    public static function id(): self
    {
        return new self(fn (mixed $value) => is_string($value) && Str::isUuid($value), reference: true);
    }

    /** Seznam ID záznamů (UUID). */
    public static function ids(): self
    {
        return new self(fn (mixed $value) => is_array($value) && array_is_list($value)
            && array_filter($value, fn (mixed $id) => ! is_string($id) || ! Str::isUuid($id)) === [], reference: true);
    }

    public static function integer(): self
    {
        return new self(fn (mixed $value) => is_int($value));
    }

    /** Stálý kód bez osobních údajů (důvod, jméno modulu): tvar {@see Named::PATTERN}. */
    public static function code(): self
    {
        return new self(fn (mixed $value) => is_string($value) && preg_match('/'.Named::PATTERN.'/', $value) === 1);
    }

    /** Den firmy (`Y-m-d`), ne okamžik: třeba den, za který se počítal strop. */
    public static function date(): self
    {
        return new self(function (mixed $value) {
            if (! is_string($value)) {
                return false;
            }
            try {
                LocalDate::fromString($value);
            } catch (InvalidArgumentException) {
                return false;
            }

            return true;
        });
    }

    /** Okamžik v ISO 8601 s posunem pásma firmy (`2026-11-12T08:00:00+01:00`, {@see IsoTimeRange::instantIn()}). */
    public static function instant(): self
    {
        return new self(fn (mixed $value) => is_string($value) && IsoTimeRange::instant($value)?->format(DATE_ATOM) === $value);
    }

    public static function boolean(): self
    {
        return new self(fn (mixed $value) => is_bool($value));
    }

    /**
     * Hodnota z pevného výčtu: hodnoty, nebo případy enumu (v payloadu jejich `value`).
     */
    public static function oneOf(string|int|BackedEnum ...$values): self
    {
        $allowed = array_map(fn (string|int|BackedEnum $value) => $value instanceof BackedEnum ? $value->value : $value, $values);

        return new self(fn (mixed $value) => in_array($value, $allowed, true));
    }

    /** Seznam různých hodnot z pevného výčtu (třeba které údaje se doplnily), bez hodnot samotných. */
    public static function subsetOf(string ...$values): self
    {
        return new self(function (mixed $value) use ($values): bool {
            if (! is_array($value) || ! array_is_list($value) || array_filter($value, fn (mixed $item) => ! is_string($item)) !== []) {
                return false;
            }

            /** @var list<string> $value */
            return array_unique($value) === $value && array_diff($value, $values) === [];
        });
    }

    /**
     * Seznam změn položek seznamu bez hodnot (třeba úprava položek konceptu): každá změna je
     * `{line: pořadí od 1, change: added|removed|changed, fields: kódy změněných polí z `$fields`}`; jen změněná položka
     * má pole, přidaná a odebraná prázdný seznam.
     */
    public static function lineChanges(string ...$fields): self
    {
        $field = self::subsetOf(...$fields);

        return new self(fn (mixed $value) => is_array($value) && array_is_list($value) && array_filter($value, fn (mixed $change) => ! is_array($change)
            || array_keys($change) !== ['line', 'change', 'fields'] || ! is_int($change['line']) || $change['line'] < 1
            || ! in_array($change['change'], ['added', 'removed', 'changed'], true) || ! $field->accepts($change['fields'])
            || ($change['fields'] === []) === ($change['change'] === 'changed')) === []);
    }

    public function nullable(): self
    {
        $accepts = $this->accepts;

        return new self(fn (mixed $value) => $value === null || $accepts($value), $this->reference);
    }

    public function accepts(mixed $value): bool
    {
        return ($this->accepts)($value);
    }
}
