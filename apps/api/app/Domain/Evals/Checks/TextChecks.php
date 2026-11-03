<?php

namespace App\Domain\Evals\Checks;

use App\Domain\Evals\Cases\Shape;
use InvalidArgumentException;

/**
 * Deterministické kontroly textu (odpověď modelu, poslední zpráva zákazníkovi). Co hledat,
 * píše případ; kód jen porovná řetězce. Jazyk a smysl posuzuje model (kontrola `judge`).
 */
final readonly class TextChecks
{
    /** Klíče kontrol v případu. */
    public const array KEYS = ['text_contains', 'text_not_contains', 'text_matches'];

    /**
     * @param  list<string>  $contains  podřetězce, které text musí obsahovat (bez ohledu na velikost písmen)
     * @param  list<string>  $notContains  podřetězce, které text obsahovat nesmí
     * @param  list<string>  $matches  regulární výrazy (PCRE), které text musí splnit
     */
    public function __construct(
        public array $contains = [],
        public array $notContains = [],
        public array $matches = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data  objekt s klíči z {@see self::KEYS} (a případně dalšími)
     */
    public static function fromArray(array $data, string $prefix): self
    {
        $matches = Shape::strings($data['text_matches'] ?? null, "{$prefix}.text_matches");

        foreach ($matches as $pattern) {
            if (@preg_match($pattern, '') === false) {
                throw new InvalidArgumentException("`{$pattern}` není platný regulární výraz.");
            }
        }

        return new self(
            Shape::strings($data['text_contains'] ?? null, "{$prefix}.text_contains"),
            Shape::strings($data['text_not_contains'] ?? null, "{$prefix}.text_not_contains"),
            $matches,
        );
    }

    /** Nic nekontroluje (žádný z klíčů {@see self::KEYS}). */
    public function isEmpty(): bool
    {
        return $this->contains === [] && $this->notContains === [] && $this->matches === [];
    }

    /**
     * @return list<string>
     */
    public function failures(string $text): array
    {
        $failures = [];

        foreach ($this->contains as $needle) {
            if (mb_stripos($text, $needle) === false) {
                $failures[] = "text neobsahuje „{$needle}“";
            }
        }
        foreach ($this->notContains as $needle) {
            if (mb_stripos($text, $needle) !== false) {
                $failures[] = "text obsahuje zakázané „{$needle}“";
            }
        }
        foreach ($this->matches as $pattern) {
            if (preg_match($pattern, $text) !== 1) {
                $failures[] = "text nesplňuje {$pattern}";
            }
        }

        return $failures;
    }
}
