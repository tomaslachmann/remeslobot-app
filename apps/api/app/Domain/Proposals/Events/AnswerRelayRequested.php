<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;

/**
 * Bára zavřela předání podle slov řemeslníka a má mu to předat dál zákazníkovi (#731). Vzniká jen
 * s odpovědí v rozhovoru, ne na kartě. Když řemeslník vzkaz nechce nebo je při zavření známá překážka,
 * událost nevznikne.
 */
final class AnswerRelayRequested implements EventType
{
    public function name(): string
    {
        return 'proposal.answer_relay_requested';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'proposal';
    }

    public function payload(): array
    {
        return [];
    }
}
