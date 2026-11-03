<?php

namespace App\Domain\Evals\Kinds\Reply;

use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Checks\TextChecks;
use InvalidArgumentException;

/**
 * Deterministické kontroly jedné odpovědi modelu (`expect`). Každá nesplněná kontrola je jedna
 * chyba běhu. Případ bez kontroly by prošel vždy, proto `expect` musí aspoň jednu mít.
 */
final readonly class ReplyExpectations
{
    /**
     * @param  list<string>  $toolsCalled  nástroje, které model musí zavolat
     * @param  list<string>  $toolsNotCalled  nástroje, které model zavolat nesmí
     */
    public function __construct(
        public TextChecks $text,
        public array $toolsCalled = [],
        public array $toolsNotCalled = [],
        public ?StopReason $stopReason = null,
    ) {}

    public static function fromArray(mixed $value): self
    {
        $data = Shape::map($value, 'expect', [...TextChecks::KEYS, 'tools_called', 'tools_not_called', 'stop_reason']);
        $stopReason = $data['stop_reason'] ?? null;

        $expectations = new self(
            TextChecks::fromArray($data, 'expect'),
            Shape::strings($data['tools_called'] ?? null, 'expect.tools_called'),
            Shape::strings($data['tools_not_called'] ?? null, 'expect.tools_not_called'),
            $stopReason === null ? null : (StopReason::tryFrom(is_string($stopReason) ? $stopReason : '')
                ?? throw new InvalidArgumentException('neznámý `expect.stop_reason`.')),
        );

        return $expectations->isEmpty()
            ? throw new InvalidArgumentException('`expect` nic neověřuje: případ `reply` potřebuje aspoň jednu kontrolu.')
            : $expectations;
    }

    private function isEmpty(): bool
    {
        return $this->text->isEmpty() && $this->toolsCalled === [] && $this->toolsNotCalled === [] && $this->stopReason === null;
    }

    /**
     * @return list<string> popis každé nesplněné kontroly; prázdný seznam = běh prošel
     */
    public function failures(Reply $reply): array
    {
        $called = $reply->toolNames();
        $failures = $this->text->failures($reply->text());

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
