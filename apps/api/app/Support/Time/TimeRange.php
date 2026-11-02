<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/** Neprázdný interval okamžiků [od, do); oba konce jsou v UTC. */
final readonly class TimeRange
{
    public CarbonImmutable $start;

    public CarbonImmutable $end;

    public function __construct(DateTimeInterface $start, DateTimeInterface $end)
    {
        $this->start = CarbonImmutable::instance($start)->utc();
        $this->end = CarbonImmutable::instance($end)->utc();
        if ($this->start >= $this->end) {
            throw new InvalidArgumentException('Časový interval musí mít kladnou délku.');
        }
    }

    public function contains(self $other): bool
    {
        return $this->start <= $other->start && $this->end >= $other->end;
    }

    public function intersection(self $other): ?self
    {
        $start = max($this->start, $other->start);
        $end = min($this->end, $other->end);

        return $start < $end ? new self($start, $end) : null;
    }

    /** @return list<self> */
    public function without(self $blocked): array
    {
        $overlap = $this->intersection($blocked);
        if ($overlap === null) {
            return [$this];
        }
        $result = [];
        if ($this->start < $overlap->start) {
            $result[] = new self($this->start, $overlap->start);
        }
        if ($overlap->end < $this->end) {
            $result[] = new self($overlap->end, $this->end);
        }

        return $result;
    }
}
