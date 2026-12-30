<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\History;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Background\OutboundDelivery;
use App\Domain\Evals\Kinds\Turn\Background\Rounds;
use App\Domain\Evals\Kinds\Turn\Fixtures\AnsweredInputs;
use App\Domain\Evals\Kinds\Turn\Fixtures\Decided\ApprovedReplies;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\Trajectory\SeedReference;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\DatabaseClock;
use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * `fixtures.history`: dřívější rozhovor zákazníka s Bárou v místnosti případu, od nejstarší zprávy. `customer` je zpráva
 * zákazníka (přes `Inbox`), `assistant` zpráva Báry (schválená řemeslníkem a odeslaná dispečerem, první v kanálu dostane
 * oznámení AI). `at` je čas zprávy ({@see SeedTime}); vložené texty smí mít `{date:+1 day}`. Všechno v historii je vyřízené
 * ({@see AnsweredInputs}), měřený tah odpovídá až na `fixtures.messages`, které na ni navazují. Zpráva Báry smí mít
 * `claims`: tvrzení, která by u ní byla v provozu, s ID ze seedu ({@see SeedReference}). Potřebuje `fixtures.member`.
 *
 * ```yaml
 * history:
 *   channel: sms
 *   from: '+420777123456'
 *   entries:
 *     - {at: '-3 days 10:00', customer: 'Dobrý den, kdy přijedete?'}
 *     - {at: '-3 days 10:05', assistant: 'Ve čtvrtek v devět.', claims: [{kind: appointment, appointment_id: {fixture: appointments.0}}]}
 * ```
 */
final readonly class HistoryFixture implements Fixture
{
    /** Nejvýš tolik kol odeslání: konec okna na vrácení a pak tiché hodiny. */
    private const int MAX_ROUNDS = 5;

    private const array AUTHORS = ['customer', 'assistant'];

    public function __construct(
        private AnsweredInputs $answered,
        private ApprovedReplies $replies,
        private OutboundDelivery $delivery,
        private Actions $actions,
    ) {}

    public function name(): string
    {
        return 'history';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $history = Shape::map($config, 'fixtures.history', ['channel', 'from', 'entries']);
        $channel = Shape::string($history['channel'] ?? null, 'fixtures.history.channel');
        $from = Shape::string($history['from'] ?? null, 'fixtures.history.from');
        $entries = array_map(self::entry(...), Shape::list($history['entries'] ?? null, 'fixtures.history.entries', allowEmpty: false));
        if ($entries[0]['author'] !== 'customer') {
            throw new InvalidArgumentException('`fixtures.history` má začínat zprávou zákazníka: místnost otevírá on.');
        }
        foreach ($entries as $index => $entry) {
            if ($index > 0 && $entry['at'] <= $entries[$index - 1]['at']) {
                throw new InvalidArgumentException('`fixtures.history.entries` mají jít od nejstarší zprávy.');
            }
        }

        return function (TurnWorld $world) use ($channel, $from, $entries): void {
            foreach ($entries as $entry) {
                SeedTime::during($entry['at'], fn () => DatabaseClock::during($entry['at'], fn () => $entry['author'] === 'customer'
                    ? $world->receive($channel, $from, $entry['body'])
                    : $this->say($world, $entry['body'], $entry['claims'])));
            }
            $this->answered->close($world, $world->subject(), AssistantMode::Customer);
        };
    }

    /**
     * Bára odpoví na poslední zprávu zákazníka a zpráva odejde.
     *
     * @param  list<array<string, string|SeedReference>>  $claims
     */
    private function say(TurnWorld $world, string $body, array $claims): void
    {
        $this->answered->close($world, $world->subject(), AssistantMode::Customer);
        $claims = array_map(fn (array $claim): array => array_map(fn (string|SeedReference $value): string => $value instanceof SeedReference ? $value->resolve($world->seeds) : $value, $claim), $claims);
        $replyTo = $world->read(fn () => RoomMessage::query()->where('room_id', $world->subject()->roomId())
            ->where('direction', MessageDirection::Inbound)->orderByDesc('created_at')->orderByDesc('id')->value('id'));
        $id = $this->replies->queue($world, 'Poslat odpověď zákazníkovi?', $body, InitiatedBy::Reply, is_string($replyTo) ? $replyTo : null, 'fixtures.history');
        Rounds::untilIdle(self::MAX_ROUNDS, fn () => $this->delivery->deliver($world), 'Zpráva z `fixtures.history` po %d kolech pořád čeká.');
        if ($world->read(fn () => RoomMessage::query()->findOrFail($id)->status) !== OutboundStatus::Sent) {
            throw new RuntimeException('Zpráva Báry z `fixtures.history` neodešla.');
        }
        if ($claims !== []) {
            $recorded = $this->actions->run(Actor::system($world->companyId), new RecordSeedClaims($id, $claims));
            if (! $recorded->ok()) {
                throw new RuntimeException("Tvrzení zprávy z `fixtures.history` se neuložila: {$recorded->reason}");
            }
        }
    }

    /**
     * @return array{at: CarbonImmutable, author: string, body: string, claims: list<array<string, string|SeedReference>>}
     */
    private static function entry(mixed $value): array
    {
        $entry = Shape::map($value, 'fixtures.history.entries', ['at', 'claims', ...self::AUTHORS]);
        $authors = array_values(array_intersect(self::AUTHORS, array_keys($entry)));
        if (count($authors) !== 1) {
            throw new InvalidArgumentException('Zpráva z `fixtures.history.entries` má mít právě jedno z `customer` a `assistant`.');
        }
        if (array_key_exists('claims', $entry) && $authors !== ['assistant']) {
            throw new InvalidArgumentException('`claims` ve `fixtures.history.entries` patří jen ke zprávě `assistant`.');
        }
        $at = SeedTime::parse($entry['at'] ?? null, 'fixtures.history.entries.at') ?? throw Shape::invalid('fixtures.history.entries.at', null, 'čas zprávy');
        if ($at->isFuture()) {
            throw new InvalidArgumentException('`fixtures.history.entries.at` má být v minulosti.');
        }

        return ['at' => $at, 'author' => $authors[0], 'body' => Shape::string(SeedTime::fill($entry[$authors[0]]), "fixtures.history.entries.{$authors[0]}"), 'claims' => array_map(self::claim(...), Shape::list($entry['claims'] ?? [], 'fixtures.history.entries.claims'))];
    }

    /** @return array<string, string|SeedReference> */
    private static function claim(mixed $value): array
    {
        $path = 'fixtures.history.entries.claims';
        $claim = [];
        foreach (Shape::map($value, $path) as $key => $field) {
            $claim[$key] = SeedReference::fromValue($field, $path) ?? Shape::string($field, $path);
        }

        return $claim;
    }
}
