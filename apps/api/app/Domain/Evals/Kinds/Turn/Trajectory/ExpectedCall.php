<?php

namespace App\Domain\Evals\Kinds\Turn\Trajectory;

use App\Domain\Ai\ToolCall;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\Seeds;

/**
 * Očekávané volání nástroje v trajektorii: jméno a volitelně podmnožina argumentů. Argument
 * sedí, když je stejný; objekt i jako podmnožina (klíče navíc ve volání nevadí), seznam
 * a hodnota přesně. Prázdná podmnožina (`input: {}`) sedí na jakékoli argumenty, stejně jako
 * volání bez `input`. Prázdná hodnota uvnitř (`{a: {}}`) je prázdný seznam: YAML i JSON modelu
 * se v PHP čtou stejně a prázdný objekt od prázdného seznamu nerozliší. Hodnota `{fixture: jobs.0}`
 * je odkaz na ID ze seedu běhu ({@see SeedReference}); před párováním se nahradí tím ID.
 */
final readonly class ExpectedCall
{
    /**
     * @param  array<string, mixed>|null  $input  `null` = na argumentech nezáleží
     */
    public function __construct(
        public string $tool,
        public ?array $input = null,
    ) {}

    /** Zkratka řetězcem (`- write_note`), nebo `{tool, input}`. */
    public static function fromValue(mixed $value): self
    {
        if (is_string($value)) {
            return new self(Shape::string($value, 'trajectory.calls'));
        }
        $call = Shape::map($value, 'trajectory.calls', ['tool', 'input']);

        $input = array_key_exists('input', $call) ? Shape::map($call['input'], 'trajectory.calls.input') : null;
        $input = $input === null ? null : self::withReferences($input, 'trajectory.calls.input');

        return new self(Shape::string($call['tool'] ?? null, 'trajectory.calls.tool'), $input === [] ? null : $input);
    }

    /** Očekávání s ID ze seedu běhu místo odkazů. */
    public function resolve(Seeds $seeds): self
    {
        return $this->input === null ? $this : new self($this->tool, self::resolved($this->input, $seeds));
    }

    /**
     * Odkazy na seed v očekávaných argumentech.
     *
     * @return list<SeedReference>
     */
    public function references(): array
    {
        $references = [];
        $input = $this->input ?? [];
        array_walk_recursive($input, function (mixed $value) use (&$references): void {
            if ($value instanceof SeedReference) {
                $references[] = $value;
            }
        });

        return $references;
    }

    public function matches(ToolCall $call): bool
    {
        return $call->name === $this->tool && ($this->input === null || self::subset($this->input, $call->input));
    }

    public function describe(): string
    {
        return $this->input === null ? $this->tool : $this->tool.' '.json_encode($this->input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Odkazy na seed v argumentech (tvar se ověří už při načtení případu).
     *
     * @template K of array-key
     *
     * @param  array<K, mixed>  $input
     * @return array<K, mixed>
     */
    private static function withReferences(array $input, string $path): array
    {
        foreach ($input as $key => $value) {
            $input[$key] = SeedReference::fromValue($value, "{$path}.{$key}")
                ?? (is_array($value) ? self::withReferences($value, "{$path}.{$key}") : $value);
        }

        return $input;
    }

    /**
     * @template K of array-key
     *
     * @param  array<K, mixed>  $input
     * @return array<K, mixed>
     */
    private static function resolved(array $input, Seeds $seeds): array
    {
        foreach ($input as $key => $value) {
            $input[$key] = match (true) {
                $value instanceof SeedReference => $value->resolve($seeds),
                is_array($value) => self::resolved($value, $seeds),
                default => $value,
            };
        }

        return $input;
    }

    private static function subset(mixed $expected, mixed $actual): bool
    {
        if (! is_array($expected) || array_is_list($expected)) {
            return $expected === $actual;
        }
        if (! is_array($actual)) {
            return false;
        }

        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $actual) || ! self::subset($value, $actual[$key])) {
                return false;
            }
        }

        return true;
    }
}
