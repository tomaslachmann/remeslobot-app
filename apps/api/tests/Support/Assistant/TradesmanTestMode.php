<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\TurnEnd;

/**
 * Režim registrovaný jen v testu: jádro tahu ho obslouží bez jediné změny. Vstupy bere z kanálu
 * `phone` (v aplikaci ho žádný režim nemá), smí víc nástrojů v jedné odpovědi a konce tahu si
 * jen zapamatuje.
 */
final class TradesmanTestMode implements TurnMode
{
    /** @var list<TurnEnd> */
    public static array $ended = [];

    public function name(): string
    {
        return AssistantMode::Tradesman->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Tradesman;
    }

    public function toolCallLimit(): int
    {
        return 8;
    }

    public function instructions(): string
    {
        return 'Testovací režim řemeslníka.';
    }

    public function thinking(): Thinking
    {
        return Thinking::Adaptive;
    }

    public function effort(): ?Effort
    {
        return null;
    }

    public function parallelToolCalls(): bool
    {
        return true;
    }

    public function sources(): array
    {
        return ['phone'];
    }

    public function handoffQuestion(): string
    {
        return 'Testovací otázka řemeslníkovi.';
    }

    public function finish(TurnEnd $end): void
    {
        self::$ended[] = $end;
    }
}
