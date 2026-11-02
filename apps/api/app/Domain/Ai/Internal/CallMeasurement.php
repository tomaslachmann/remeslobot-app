<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\Reply;
use Throwable;

/**
 * Změřené volání modelu: odpověď, nebo selhání, a k tomu latence a cena. Měří ho jen
 * {@see RecordingModel}; záznam volání i eval report čtou tytéž hodnoty.
 */
final readonly class CallMeasurement
{
    private function __construct(
        public string $provider,
        public string $model,
        private Reply|Throwable $outcome,
        public int $latencyMs,
        public ?int $firstTextMs,
        public ?int $costMicroUsd,
    ) {}

    public static function replied(string $provider, string $model, Reply $reply, int $latencyMs, ?int $firstTextMs, ?int $costMicroUsd): self
    {
        return new self($provider, $model, $reply, $latencyMs, $firstTextMs, $costMicroUsd);
    }

    public static function failed(string $provider, string $model, Throwable $error, int $latencyMs, ?int $firstTextMs): self
    {
        return new self($provider, $model, $error, $latencyMs, $firstTextMs, null);
    }

    /**
     * Odpověď, nebo vyhodí selhání.
     */
    public function reply(): Reply
    {
        return $this->outcome instanceof Reply ? $this->outcome : throw $this->outcome;
    }

    public function answer(): ?Reply
    {
        return $this->outcome instanceof Reply ? $this->outcome : null;
    }

    public function failure(): ?Throwable
    {
        return $this->outcome instanceof Throwable ? $this->outcome : null;
    }
}
