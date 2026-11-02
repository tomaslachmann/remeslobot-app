<?php

namespace App\Domain\Ai\Calls;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;

/**
 * Zaznamenané volání modelu přečtené kodekem: vstup a odpověď (u selhání `null`).
 */
final readonly class RecordedCall
{
    public function __construct(
        public string $id,
        public string $model,
        public Prompt $prompt,
        public ?Reply $reply,
    ) {}
}
