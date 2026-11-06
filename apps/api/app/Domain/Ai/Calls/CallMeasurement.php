<?php

namespace App\Domain\Ai\Calls;

use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use LogicException;
use Throwable;

/**
 * Změřené volání modelu: odpověď, nebo selhání, a k tomu latence, cena a id záznamu
 * (`recordId`, `null`, dokud se záznam nezapsal). Měří ho jen
 * záznam volání portu (`RecordingModel`); záznam volání i eval report ({@see CallMeter}) čtou
 * tytéž hodnoty.
 *
 * Selhání může mít i odpověď, která přišla, ale nesmí se použít (mimo schéma, nezaznamenaná
 * v tahu): její tokeny a cena se utratily a záznam i eval je musí ukázat.
 */
final readonly class CallMeasurement
{
    private function __construct(
        public string $provider,
        public string $model,
        private ?Reply $received,
        private ?Throwable $error,
        public int $latencyMs,
        public ?int $firstTextMs,
        public ?int $costMicroUsd,
        private ?Usage $partialUsage = null,
        public ?string $recordId = null,
        public bool $discardResponse = false,
    ) {}

    public static function replied(string $provider, string $model, Reply $reply, int $latencyMs, ?int $firstTextMs, ?int $costMicroUsd): self
    {
        return new self($provider, $model, $reply, null, $latencyMs, $firstTextMs, $costMicroUsd);
    }

    public static function failed(string $provider, string $model, Throwable $error, int $latencyMs, ?int $firstTextMs, ?Usage $usage = null, ?int $costMicroUsd = null): self
    {
        return new self($provider, $model, null, $error, $latencyMs, $firstTextMs, $costMicroUsd, $usage);
    }

    /**
     * Totéž volání s odpovědí, která nese id svého záznamu.
     */
    public function recordedAs(string $callId): self
    {
        return new self(
            $this->provider, $this->model, $this->received?->recordedAs($callId),
            $this->error instanceof ModelFailed ? $this->error->recordedAs($callId) : $this->error,
            $this->latencyMs, $this->firstTextMs, $this->costMicroUsd, $this->partialUsage, $callId, $this->discardResponse,
        );
    }

    /**
     * Totéž volání jako selhání: odpověď přišla (a utratila se), ale nesmí se použít.
     */
    public function failedWith(Throwable $error, bool $discardResponse = false): self
    {
        return new self($this->provider, $this->model, $this->received, $error, $this->latencyMs, $this->firstTextMs, $this->costMicroUsd, $this->partialUsage, $this->recordId, $discardResponse || $this->discardResponse);
    }

    public function usage(): ?Usage
    {
        return $this->received === null ? $this->partialUsage : $this->received->usage;
    }

    /**
     * Odpověď, nebo vyhodí selhání.
     */
    public function reply(): Reply
    {
        return $this->answer() ?? throw ($this->error ?? new LogicException('Volání nemá odpověď ani selhání.'));
    }

    /**
     * Odpověď, která se smí použít; `null` po selhání.
     */
    public function answer(): ?Reply
    {
        return $this->error === null ? $this->received : null;
    }

    /**
     * Odpověď poskytovatele, i když se nesmí použít; `null`, když žádná nepřišla.
     */
    public function received(): ?Reply
    {
        return $this->received;
    }

    public function failure(): ?Throwable
    {
        return $this->error;
    }
}
