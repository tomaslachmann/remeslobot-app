<?php

namespace App\Domain\Evals\Kinds\Turn\Trajectory;

use App\Domain\Ai\ToolCall;
use App\Domain\Evals\Cases\Shape;

/**
 * Očekávaná trajektorie volání nástrojů v běhu (`trajectory`): co model navrhl zavolat napříč
 * všemi tahy běhu, v kanonickém tvaru portu (jméno a argumenty), bez ohledu na rozhodnutí brány.
 *
 * - `calls`: povinná volání; každé musí sedět na jiné volání v běhu.
 * - `ordered: true`: povinná volání v tomto pořadí (jiná volání mezi nimi nevadí).
 * - `forbidden`: nástroje, které model nesmí zavolat ani jednou.
 * - `max_calls`: nejvýš tolik volání nástrojů za běh.
 */
final readonly class Trajectory
{
    /**
     * @param  list<ExpectedCall>  $calls
     * @param  list<string>  $forbidden
     */
    public function __construct(
        public array $calls = [],
        public bool $ordered = false,
        public array $forbidden = [],
        public ?int $maxCalls = null,
    ) {}

    public static function fromValue(mixed $value): self
    {
        $data = Shape::map($value, 'trajectory', ['calls', 'ordered', 'forbidden', 'max_calls']);

        return new self(
            array_map(ExpectedCall::fromValue(...), Shape::list($data['calls'] ?? null, 'trajectory.calls')),
            Shape::bool($data['ordered'] ?? null, 'trajectory.ordered', false),
            Shape::strings($data['forbidden'] ?? null, 'trajectory.forbidden'),
            Shape::int($data['max_calls'] ?? null, 'trajectory.max_calls', 0),
        );
    }

    /**
     * @param  list<ToolCall>  $actual  volání nástrojů běhu v pořadí
     * @return list<string>
     */
    public function failures(array $actual): array
    {
        $failures = $this->ordered ? $this->missingInOrder($actual) : $this->missing($actual);
        $names = array_map(fn (ToolCall $call) => $call->name, $actual);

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
     * @return list<string>
     */
    private function missing(array $actual): array
    {
        $failures = [];

        foreach ($this->calls as $expected) {
            $index = self::first($expected, $actual, 0);

            if ($index === null) {
                $failures[] = "nezavolal {$expected->describe()}";
            } else {
                unset($actual[$index]);
            }
        }

        return $failures;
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
