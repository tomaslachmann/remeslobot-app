<?php

namespace Tests\Support\Proposals;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplies;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReply;
use Tests\Support\Akce\VratData;

/**
 * Odchozí zprávy (#36) v testu: zapamatuje si, co exekutor předal, a provede prázdný příkaz
 * se zadaným klíčem, aby výsledek měl skutečný záznam příkazu.
 */
final class RecordingReplies implements CustomerReplies
{
    /** @var list<array{actor: Actor, reply: CustomerReply, key: string}> */
    public static array $sent = [];

    public function send(Actor $actor, CustomerReply $reply, string $idempotencyKey): Result
    {
        self::$sent[] = ['actor' => $actor, 'reply' => $reply, 'key' => $idempotencyKey];

        return app(Actions::class)->run($actor, new VratData, $idempotencyKey);
    }
}
