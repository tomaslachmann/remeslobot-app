<?php

namespace Tests\Support\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Rooms\Outbound\MessageTemplate;
use App\Domain\Rooms\Outbound\OutboundMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;

/**
 * Odchozí zprávy (#36) v testu: zapamatují si, co dostaly, a zprávu zapíšou do místnosti jako
 * odchozí zprávu parťáka akcí se zadaným klíčem (šablonu vykreslenou s personou, schválenou
 * odpověď jako JSON, obojí s oznámením AI, když ho zpráva nese). S `$rejectWith` zprávu odmítnou
 * výsledkem, ne výjimkou.
 */
final class RecordingOutbound implements OutboundMessages
{
    /** @var list<array{actor: Actor, message: OutboundMessage, key: string}> */
    public static array $sent = [];

    public static ?string $rejectWith = null;

    public static function reset(): void
    {
        self::$sent = [];
        self::$rejectWith = null;
        app()->bind(OutboundMessages::class, self::class);
    }

    public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
    {
        self::$sent[] = ['actor' => $actor, 'message' => $message, 'key' => $idempotencyKey];
        $body = $message->content instanceof MessageTemplate
            ? $message->content->render($message->persona)
            : json_encode($message->content->reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return app(Actions::class)->run(
            $actor,
            new WriteOutbound($message->roomId, $message->channel, $message->prefixed($body), $message->initiatedBy->value, self::$rejectWith),
            $idempotencyKey,
        );
    }
}
