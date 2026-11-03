<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use Illuminate\Support\Facades\Log;

/**
 * Akce z konzumentů termínů (otázky a oznámení řemeslníkovi, uvolnění termínu po změně jiného).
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
            Log::warning('Akce konzumenta termínů neprošla.', [
                'action' => $action::class,
                'key' => $idempotencyKey,
                'outcome' => $result->outcome->value,
                'code' => $result->data['code'] ?? null,
            ]);
        }
    }
}
