<?php

namespace App\Domain\Actions;

use Illuminate\Support\Facades\Log;

/**
 * Akce z konzumentů událostí (třeba otázky a oznámení řemeslníkovi).
 * Odmítnutí je deterministické, takže by se při opakování odmítlo znovu: zapíše se varování
 * a konzument pokračuje, aby jedna událost nezastavila konzumenta celé firmy (ADR 0038, upřesnění #128).
 */
final readonly class ConsumerActions
{
    public function __construct(private Actions $actions) {}

    public function run(Actor $actor, Action $action, string $idempotencyKey): void
    {
        $result = $this->actions->run($actor, $action, $idempotencyKey);
        if (! $result->ok()) {
            Log::warning('Akce konzumenta neprošla.', [
                'action' => $action::class,
                'key' => $idempotencyKey,
                'outcome' => $result->outcome->value,
                'code' => $result->data['code'] ?? null,
            ]);
        }
    }
}
