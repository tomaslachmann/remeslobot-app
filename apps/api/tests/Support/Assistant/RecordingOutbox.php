<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Replies\CustomerOutbox;
use App\Domain\Assistant\Replies\OutgoingMessage;

/**
 * Odchozí zprávy (#36) v testu: zprávu zapíše do místnosti jako odchozí zprávu parťáka
 * akcí se zadaným klíčem, takže ji další tah vidí v historii kanálu.
 */
final readonly class RecordingOutbox implements CustomerOutbox
{
    public function __construct(private Actions $actions) {}

    public function send(Actor $actor, OutgoingMessage $message, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, new WriteOutbound($message->roomId, $message->channel, $message->body, $message->initiatedBy->value), $idempotencyKey);
    }
}
