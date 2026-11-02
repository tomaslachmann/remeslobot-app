<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;

/**
 * Změřené volání modelu: odpověď, nebo selhání, a k tomu latence a cena. Měří ho jen
 * {@see RecordingModel}; záznam volání i eval report čtou tytéž hodnoty.
 */
final readonly class Measurement
{
    public function __construct(
        public string $provider,
        public string $model,
        public ?Reply $reply,
        public ?ModelFailed $error,
        public int $latencyMs,
        public ?int $firstTextMs,
        public ?int $costMicroUsd,
    ) {}

    public function reply(): Reply
    {
        return $this->reply ?? throw $this->error ?? ModelFailed::because('Volání modelu nevrátilo odpověď ani chybu.');
    }
}
