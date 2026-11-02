<?php

namespace App\Domain\Events\Schema;

use Closure;
use Illuminate\Support\Str;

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

    public static function integer(): self
    {
        return new self(fn (mixed $value) => is_int($value));
    }

    public static function boolean(): self
    {
        return new self(fn (mixed $value) => is_bool($value));
    }

    /** Hodnota z pevného výčtu. */
    public static function oneOf(string ...$values): self
    {
        return new self(fn (mixed $value) => in_array($value, $values, true));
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
