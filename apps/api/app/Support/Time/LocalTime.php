<?php

namespace App\Support\Time;

use InvalidArgumentException;
use Stringable;

/**
 * Místní čas dne (H:i) bez data a časového pásma. 24:00 je konec dne.
 */
final readonly class LocalTime implements Stringable
{
    private function __construct(
        private int $hour,
        private int $minute,
    ) {}

    public static function fromString(string $time): self
    {
        if (preg_match('/\A(\d{2}):([0-5]\d)\z/', $time, $parts) !== 1 || (int) $parts[1] * 60 + (int) $parts[2] > 24 * 60) {
            throw new InvalidArgumentException("Neplatný čas {$time}, čekám H:i.");
        }

        return new self((int) $parts[1], (int) $parts[2]);
    }

    public function secondsSinceMidnight(): int
    {
        return $this->hour * 3600 + $this->minute * 60;
    }

    public function __toString(): string
    {
        return sprintf('%02d:%02d', $this->hour, $this->minute);
    }
}
