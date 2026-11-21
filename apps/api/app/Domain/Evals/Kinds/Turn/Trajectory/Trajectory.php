<?php

namespace App\Domain\Evals\Kinds\Turn\Trajectory;

use App\Domain\Ai\ToolCall;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\Seeds;
use InvalidArgumentException;

/**
 * Očekávaná trajektorie volání nástrojů v běhu (`trajectory`): co model navrhl zavolat napříč
 * všemi tahy běhu, v kanonickém tvaru portu (jméno a argumenty), bez ohledu na rozhodnutí brány.
 *
 * - `calls`: povinná volání; argumenty smí odkazovat na ID ze seedu ({@see SeedReference}). Každé
 *   musí sedět na jiné volání v běhu (párování, které jich pokryje co nejvíc, takže obecné
 *   očekávání nesebere volání konkrétnějšímu).
 * - `ordered: true`: povinná volání v tomto pořadí (jiná volání mezi nimi nevadí).
 * - `one_of`: aspoň jedno z těchto volání musí v běhu zaznít (přijatelná rozhodnutí; složka → rozhodnutí, #228).
 * - `forbidden`: nástroje, které model nesmí zavolat ani jednou.
 * - `max_calls`: nejvýš tolik volání nástrojů za běh.
 */
final readonly class Trajectory
{
    /**
     * @param  list<ExpectedCall>  $calls
     * @param  list<string>  $forbidden
     * @param  list<ExpectedCall>  $oneOf
     */
    public function __construct(
        public array $calls = [],
        public bool $ordered = false,
        public array $forbidden = [],
        public ?int $maxCalls = null,
        public array $oneOf = [],
    ) {}

    /** Bez `trajectory` se trajektorie nekontroluje; uvedená musí něco ověřit. */
    public static function fromValue(mixed $value): self
    {
        $data = Shape::map($value, 'trajectory', ['calls', 'ordered', 'forbidden', 'max_calls', 'one_of']);

        $trajectory = new self(
            array_map(ExpectedCall::fromValue(...), Shape::list($data['calls'] ?? null, 'trajectory.calls')),
            Shape::bool($data['ordered'] ?? null, 'trajectory.ordered', false),
            Shape::strings($data['forbidden'] ?? null, 'trajectory.forbidden'),
            Shape::int($data['max_calls'] ?? null, 'trajectory.max_calls', 0),
            array_map(ExpectedCall::fromValue(...), Shape::list($data['one_of'] ?? null, 'trajectory.one_of')),
        );

        return $value !== null && $trajectory->calls === [] && $trajectory->oneOf === [] && $trajectory->forbidden === [] && $trajectory->maxCalls === null
            ? throw new InvalidArgumentException('`trajectory` nic neověřuje: uveď `calls`, `one_of`, `forbidden` nebo `max_calls`.')
            : $trajectory;
    }

    /**
     * Ověří při načtení případu, že odkazy na seed míří na fixtury případu a na pořadí, které
     * jejich seznam má. Překlep (`{fixture: job.0}`) tak spadne dřív, než běh zaplatí volání
     * modelu.
     *
     * @param  array<array-key, mixed>  $fixtures  `fixtures` případu
     *
     * @throws InvalidArgumentException když odkaz míří mimo seed případu
     */
    public function assertSeeded(array $fixtures): void
    {
        foreach ([...$this->calls, ...$this->oneOf] as $call) {
            foreach ($call->references() as $reference) {
                $reference->assertIn($fixtures);
            }
        }
    }

    /**
     * @param  list<ToolCall>  $actual  volání nástrojů běhu v pořadí
     * @param  Seeds  $seeds  ID ze seedu běhu pro odkazy `{fixture: …}` v očekávaných voláních
     * @return list<string>
     */
    public function failures(array $actual, Seeds $seeds = new Seeds): array
    {
        $calls = array_map(fn (ExpectedCall $call) => $call->resolve($seeds), $this->calls);

        $oneOf = array_map(fn (ExpectedCall $call) => $call->resolve($seeds), $this->oneOf);

        return (new self($calls, $this->ordered, $this->forbidden, $this->maxCalls, $oneOf))->check($actual);
    }

    /**
     * @param  list<ToolCall>  $actual
     * @return list<string>
     */
    private function check(array $actual): array
    {
        $failures = $this->ordered ? $this->missingInOrder($actual) : $this->missing($actual);
        $names = array_map(fn (ToolCall $call) => $call->name, $actual);

        if ($this->oneOf !== [] && ! $this->anyOf($actual)) {
            $failures[] = sprintf('nezavolal žádné z: %s (volal: %s)', implode(' | ', array_map(fn (ExpectedCall $call) => $call->describe(), $this->oneOf)), implode(', ', $names) ?: 'nic');
        }

        foreach ($this->forbidden as $tool) {
            if (in_array($tool, $names, true)) {
                $failures[] = "zavolal zakázaný nástroj {$tool}";
            }
        }
        if ($this->maxCalls !== null && count($actual) > $this->maxCalls) {
            $failures[] = sprintf('volal nástroje %d×, nejvýš %d×', count($actual), $this->maxCalls);
        }

        return $failures;
    }

    /**
     * @param  list<ToolCall>  $actual
     */
    private function anyOf(array $actual): bool
    {
        foreach ($this->oneOf as $expected) {
            if (self::first($expected, $actual, 0) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Neuspořádaná volání: největší párování očekávání na různá volání (zlepšující cesty), ne
     * hladově podle pořadí v případu.
     *
     * @param  list<ToolCall>  $actual
     * @return list<string>
     */
    private function missing(array $actual): array
    {
        /** @var array<int, int> $pairs volání => očekávání */
        $pairs = [];
        $failures = [];

        foreach ($this->calls as $index => $expected) {
            $visited = [];

            if (! $this->pair($index, $actual, $pairs, $visited)) {
                $failures[] = "nezavolal {$expected->describe()}";
            }
        }

        return $failures;
    }

    /**
     * Najde očekávání `$index` volání: volné, nebo uvolněné přesunem jeho dosavadního očekávání.
     *
     * @param  list<ToolCall>  $actual
     * @param  array<int, int>  $pairs
     * @param  array<int, true>  $visited
     */
    private function pair(int $index, array $actual, array &$pairs, array &$visited): bool
    {
        foreach ($actual as $call => $toolCall) {
            if (isset($visited[$call]) || ! $this->calls[$index]->matches($toolCall)) {
                continue;
            }
            $visited[$call] = true;

            if (! isset($pairs[$call]) || $this->pair($pairs[$call], $actual, $pairs, $visited)) {
                $pairs[$call] = $index;

                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<ToolCall>  $actual
     * @return list<string>
     */
    private function missingInOrder(array $actual): array
    {
        $from = 0;

        foreach ($this->calls as $position => $expected) {
            $index = self::first($expected, $actual, $from);

            if ($index === null) {
                return [sprintf('nezavolal v pořadí %d. %s (volal: %s)', $position + 1, $expected->describe(), implode(', ', array_map(fn (ToolCall $call) => $call->name, $actual)) ?: 'nic')];
            }
            $from = $index + 1;
        }

        return [];
    }

    /**
     * @param  array<int, ToolCall>  $actual
     */
    private static function first(ExpectedCall $expected, array $actual, int $from): ?int
    {
        foreach ($actual as $index => $call) {
            if ($index >= $from && $expected->matches($call)) {
                return $index;
            }
        }

        return null;
    }
}
