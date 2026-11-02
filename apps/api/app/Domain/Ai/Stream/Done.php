<?php

namespace App\Domain\Ai\Stream;

use App\Domain\Ai\StopReason;

/**
 * Volání skončilo a je zaznamenané; odpověď se smí použít.
 */
final readonly class Done implements Event
{
    public function __construct(public StopReason $stopReason) {}

    public function payload(): array
    {
        return ['type' => 'done', 'stop_reason' => $this->stopReason->value];
    }
}
