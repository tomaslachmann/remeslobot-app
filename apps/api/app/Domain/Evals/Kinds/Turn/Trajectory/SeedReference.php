<?php

namespace App\Domain\Evals\Kinds\Turn\Trajectory;

use App\Domain\Evals\Kinds\Turn\World\Seeds;
use InvalidArgumentException;
use JsonSerializable;
use RuntimeException;

/**
 * Odkaz očekávaného argumentu na ID ze seedu běhu: `{fixture: jobs.0}` je ID první zakázky
 * z `fixtures.jobs` (review #440, kolo 2, S1). Argument sedí, jen když je přesně tohle ID; `null`
 * ani jiné ID nesedí. Objekt s jediným klíčem `fixture` je proto v `input` vždy odkaz.
 */
final readonly class SeedReference implements JsonSerializable
{
    public const string KEY = 'fixture';

    public function __construct(
        public string $fixture,
        public int $index,
    ) {}

    /** Odkaz, je-li `$value` objekt s jediným klíčem `fixture`, jinak `null`. */
    public static function fromValue(mixed $value, string $path): ?self
    {
        if (! is_array($value) || array_keys($value) !== [self::KEY]) {
            return null;
        }
        $reference = $value[self::KEY];
        $parts = is_string($reference) ? explode('.', $reference) : [];

        if (count($parts) !== 2 || $parts[0] === '' || ! ctype_digit($parts[1])) {
            throw new InvalidArgumentException("`{$path}`: odkaz na seed má tvar `{fixture: jobs.0}` (fixtura a pořadí od nuly).");
        }

        return new self($parts[0], (int) $parts[1]);
    }

    /**
     * Odkaz míří na fixturu z `fixtures` případu a na pořadí v jejím seznamu (ověří se při
     * načtení, dřív než běh zaplatí volání modelu).
     *
     * @param  array<array-key, mixed>  $fixtures  `fixtures` případu
     */
    public function assertIn(array $fixtures): void
    {
        if (! array_key_exists($this->fixture, $fixtures)) {
            throw new InvalidArgumentException("Odkaz `{$this->describe()}` v trajektorii: případ nemá `fixtures.{$this->fixture}`.");
        }
        $items = $fixtures[$this->fixture];

        if (! is_array($items) || ! array_key_exists($this->index, array_values($items))) {
            throw new InvalidArgumentException("Odkaz `{$this->describe()}` v trajektorii: `fixtures.{$this->fixture}` nemá položku s pořadím {$this->index} (počítá se od nuly).");
        }
    }

    /** ID ze seedu; odkaz na agregát, který seed nezaložil, je chyba případu. */
    public function resolve(Seeds $seeds): string
    {
        return $seeds->id($this->fixture, $this->index)
            ?? throw new RuntimeException("Odkaz `{$this->describe()}` v trajektorii míří na agregát, který seed (`fixtures.{$this->fixture}`) nezaložil.");
    }

    public function describe(): string
    {
        return "{fixture: {$this->fixture}.{$this->index}}";
    }

    /** @return array{fixture: string} */
    public function jsonSerialize(): array
    {
        return [self::KEY => "{$this->fixture}.{$this->index}"];
    }
}
