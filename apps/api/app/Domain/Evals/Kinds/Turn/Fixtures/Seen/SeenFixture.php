<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Seen;

use App\Domain\Actions\Actor;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Tenancy\UserContext;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * `fixtures.seen`: řemeslník z `fixtures.member` viděl svůj rozhovor po poslední záznam seedu
 * (CONTEXT: Minule, #461), třeba po své zprávy z `fixtures.tradesman_messages`. Co parťák napíše
 * v tazích běhu, jsou pak změny od Minule pro větu o změnách (`outcome.change_sentence`).
 *
 * ```yaml
 * seen: true
 * ```
 */
final readonly class SeenFixture implements Fixture
{
    public function __construct(private Conversation $conversation) {}

    public function name(): string
    {
        return 'seen';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        if (! Shape::bool($config, 'fixtures.seen', false)) {
            throw new InvalidArgumentException('`fixtures.seen` je jen `true`: bez Minule ho vynech.');
        }

        return function (TurnWorld $world): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.seen` potřebuje řemeslníka z `fixtures.member`.');
            $result = $world->read(fn () => UserContext::run($member, function () use ($world, $member) {
                $last = ConversationEntry::query()->max('seq');

                return $this->conversation->markSeen(Actor::tradesman($world->companyId, $member), is_numeric($last) ? (int) $last : 0);
            }));
            if (! $result->ok()) {
                throw new RuntimeException("Minule z `fixtures.seen` nešlo zapsat: {$result->reason}");
            }
        };
    }
}
