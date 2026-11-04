<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\TradesmanMessages;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\Subjects\Conversation\ConversationWorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * `fixtures.tradesman_messages`: zprávy řemeslníka z `fixtures.member` parťákovi v aplikaci
 * (#219), v pořadí, jak je napsal. Začnou rozhovor řemeslníka: tahy běží nad ním
 * ({@see ConversationWorldSubject}), případ patří do režimu `tradesman`.
 *
 * ```yaml
 * tradesman_messages:
 *   - Co mám zítra?
 * ```
 */
final readonly class TradesmanMessagesFixture implements Fixture
{
    public function __construct(private Conversation $conversation) {}

    public function name(): string
    {
        return 'tradesman_messages';
    }

    public function opensConversation(): bool
    {
        return true;
    }

    public function prepare(mixed $config): Closure
    {
        $messages = array_map(
            fn (mixed $message) => Shape::string($message, 'fixtures.tradesman_messages'),
            Shape::list($config, 'fixtures.tradesman_messages', allowEmpty: false),
        );

        return function (TurnWorld $world) use ($messages): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.tradesman_messages` potřebují řemeslníka z `fixtures.member`.');

            foreach ($messages as $text) {
                $this->write($world, $member, $text);
            }
            $world->open(new ConversationWorldSubject($member));
        };
    }

    private function write(TurnWorld $world, string $member, string $text): void
    {
        try {
            $result = UserContext::run($member, fn (): Result => $this->conversation->append(
                Actor::tradesman($world->companyId, $member),
                new AppendEntry((string) Str::uuid7(), $member, 'text_user', ['text' => $text]),
            ));
        } catch (Rejection $rejected) {
            throw new RuntimeException("Zprávu řemeslníka z `fixtures.tradesman_messages` nešlo zapsat: {$rejected->getMessage()}", previous: $rejected);
        }
        if (! $result->ok()) {
            throw new RuntimeException("Zprávu řemeslníka z `fixtures.tradesman_messages` nešlo zapsat: {$result->reason}");
        }
    }
}
