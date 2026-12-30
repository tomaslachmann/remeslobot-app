<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Messages;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;

/**
 * `fixtures.messages`: příchozí zprávy zákazníka v pořadí, jak je doručí poskytovatel kanálu
 * (přes `Inbox`). Všechny musí přijít do jedné místnosti, místnosti případu (jinak běh spadne
 * při seedu, {@see TurnWorld::receive()}); simulovaný zákazník pokračuje kanálem a odesílatelem
 * poslední. Bez `from` je odesílatel skrytý. Text smí mít den relativně k běhu ({@see SeedTime::fill()}).
 *
 * ```yaml
 * messages:
 *   - {channel: sms, from: '+420777123456', body: 'Dobrý den, kape mi baterie.'}
 * ```
 */
final readonly class MessagesFixture implements Fixture
{
    public function name(): string
    {
        return 'messages';
    }

    public function opensConversation(): bool
    {
        return true;
    }

    public function prepare(mixed $config): Closure
    {
        $messages = array_map(function (mixed $value): array {
            $message = Shape::map($value, 'fixtures.messages', ['channel', 'from', 'body']);
            $from = $message['from'] ?? null;

            return [
                'channel' => Shape::string($message['channel'] ?? null, 'fixtures.messages.channel'),
                'from' => $from === null ? null : Shape::string($from, 'fixtures.messages.from'),
                'body' => Shape::string(SeedTime::fill($message['body'] ?? null), 'fixtures.messages.body'),
            ];
        }, Shape::list($config, 'fixtures.messages', allowEmpty: false));

        return function (TurnWorld $world) use ($messages): void {
            foreach ($messages as $message) {
                $world->receive($message['channel'], $message['from'], $message['body']);
            }
        };
    }
}
