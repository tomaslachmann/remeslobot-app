<?php

namespace App\Domain\Ai\Internal\Evals;

use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use InvalidArgumentException;

/**
 * Deterministické kontroly odpovědi. Každá nesplněná kontrola je jedna chyba případu.
 */
final readonly class Expectations
{
    /**
     * @param  list<string>  $textContains  podřetězce, které text musí obsahovat (bez ohledu na velikost písmen)
     * @param  list<string>  $textNotContains  podřetězce, které text obsahovat nesmí
     * @param  list<string>  $textMatches  regulární výrazy (PCRE), které text musí splnit
     * @param  list<string>  $toolsCalled  nástroje, které model musí zavolat
     * @param  list<string>  $toolsNotCalled  nástroje, které model zavolat nesmí
     */
    public function __construct(
        public array $textContains = [],
        public array $textNotContains = [],
        public array $textMatches = [],
        public array $toolsCalled = [],
        public array $toolsNotCalled = [],
        public ?StopReason $stopReason = null,
    ) {}

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data, string $path): self
    {
        $known = ['text_contains', 'text_not_contains', 'text_matches', 'tools_called', 'tools_not_called', 'stop_reason'];

        if ($unknown = array_diff(array_keys($data), $known)) {
            throw new InvalidArgumentException("{$path}: neznámé kontroly v `expect`: ".implode(', ', $unknown).'.');
        }

        $strings = function (string $key) use ($data, $path): array {
            $value = $data[$key] ?? [];

            if (! is_array($value) || array_filter($value, fn ($item) => ! is_string($item)) !== []) {
                throw new InvalidArgumentException("{$path}: `expect.{$key}` musí být seznam řetězců.");
            }

            /** @var list<string> */
            return array_values($value);
        };

        $stopReason = $data['stop_reason'] ?? null;

        foreach ($strings('text_matches') as $pattern) {
            if (@preg_match($pattern, '') === false) {
                throw new InvalidArgumentException("{$path}: `{$pattern}` není platný regulární výraz.");
            }
        }

        return new self(
            textContains: $strings('text_contains'),
            textNotContains: $strings('text_not_contains'),
            textMatches: $strings('text_matches'),
            toolsCalled: $strings('tools_called'),
            toolsNotCalled: $strings('tools_not_called'),
            stopReason: $stopReason === null ? null : (StopReason::tryFrom(is_string($stopReason) ? $stopReason : '')
                ?? throw new InvalidArgumentException("{$path}: neznámý `expect.stop_reason`.")),
        );
    }

    /**
     * @return list<string> popis každé nesplněné kontroly; prázdný seznam = případ prošel
     */
    public function failures(Reply $reply): array
    {
        $text = $reply->text();
        $called = array_map(fn ($call) => $call->name, $reply->toolCalls());
        $failures = [];

        foreach ($this->textContains as $needle) {
            if (mb_stripos($text, $needle) === false) {
                $failures[] = "text neobsahuje „{$needle}“";
            }
        }
        foreach ($this->textNotContains as $needle) {
            if (mb_stripos($text, $needle) !== false) {
                $failures[] = "text obsahuje zakázané „{$needle}“";
            }
        }
        foreach ($this->textMatches as $pattern) {
            if (preg_match($pattern, $text) !== 1) {
                $failures[] = "text nesplňuje {$pattern}";
            }
        }
        foreach ($this->toolsCalled as $tool) {
            if (! in_array($tool, $called, true)) {
                $failures[] = "nezavolal nástroj {$tool}";
            }
        }
        foreach ($this->toolsNotCalled as $tool) {
            if (in_array($tool, $called, true)) {
                $failures[] = "zavolal zakázaný nástroj {$tool}";
            }
        }
        if ($this->stopReason !== null && $reply->stopReason !== $this->stopReason) {
            $failures[] = "skončil {$reply->stopReason->value}, čekáno {$this->stopReason->value}";
        }

        return $failures;
    }
}
