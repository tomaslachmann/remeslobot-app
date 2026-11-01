<?php

namespace App\Domain\Actions;

final readonly class Result
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public Outcome $outcome,
        public string $invocationId,
        public array $data = [],
        public ?string $reason = null,
        public bool $replayed = false,
    ) {}

    public function ok(): bool
    {
        return $this->outcome === Outcome::Ok;
    }
}
