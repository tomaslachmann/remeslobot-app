<?php

namespace App\Domain\Ai\Internal\Recording;

use App\Domain\Ai\Reply;
use Throwable;

/**
 * Změřené volání modelu: odpověď, nebo selhání, a k tomu latence, cena a id záznamu. Měří ho jen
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
     * Totéž volání s odpovědí, která nese id svého záznamu.
     */
    public function recordedAs(string $callId): self
    {
        return $this->outcome instanceof Reply
            ? new self($this->provider, $this->model, $this->outcome->recordedAs($callId), $this->latencyMs, $this->firstTextMs, $this->costMicroUsd)
            : $this;
    }

    /**
     * Totéž volání jako selhání: odpověď přišla, ale nesmí se použít.
     */
    public function failedWith(Throwable $error): self
    {
        return new self($this->provider, $this->model, $error, $this->latencyMs, $this->firstTextMs, $this->costMicroUsd);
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
