<?php

namespace App\Domain\Ai\Internal\Transport;

/** Monotónní termín jednoho volání, společný pro připojení, opakování i čtení. */
final readonly class Deadline
{
    private float $at;

    public function __construct(float $seconds)
    {
        if ($seconds <= 0) {
            throw new \InvalidArgumentException('Timeout modelu musí být kladný.');
        }
        $this->at = hrtime(true) / 1e9 + $seconds;
    }

    public function remaining(): float
    {
        $remaining = $this->at - hrtime(true) / 1e9;
        if ($remaining <= 0) {
            throw TransportFailed::timeout();
        }

        return $remaining;
    }
}
