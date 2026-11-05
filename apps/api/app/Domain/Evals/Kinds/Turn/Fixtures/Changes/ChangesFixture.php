<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Changes;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalRefKind;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\Fixtures\Waiting\ProposalSeeds;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * `fixtures.changes`: co se stalo po Minule, bez tahu kolem: záznamy parťáka v rozhovoru v pořadí
 * (`kind` a `body` jako v aplikaci), nebo nový čekající návrh se záznamem, který na něj odkazuje.
 * `at` je čas zápisu; texty smí zmínit den běhu ({@see SeedTime::fill()}).
 *
 * ```yaml
 * changes:
 *   - {at: '-3 hours', kind: text_assistant, body: {text: 'Dne {date:+1 day} v 9:00 máš Novákovou.'}}
 *   - {at: '-1 hour', proposal: {type: notice, payload: {text: Zaplatila Benešová.}}}
 * ```
 */
final readonly class ChangesFixture implements Fixture
{
    public function __construct(private Conversation $conversation, private ProposalSeeds $seeds) {}

    public function name(): string
    {
        return 'changes';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $items = array_map(self::item(...), Shape::list($config, 'fixtures.changes', allowEmpty: false));

        return function (TurnWorld $world) use ($items): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.changes` potřebují řemeslníka z `fixtures.member`.');

            foreach ($items as $item) {
                SeedTime::during($item['at'], function () use ($world, $member, $item): void {
                    $world->read(fn () => UserContext::run($member, fn () => $this->write($world, $member, $item)));
                });
            }
        };
    }

    /**
     * @param  array{at: ?CarbonImmutable, kind: string, body: array<string, mixed>, proposal: ?array{type: string, payload: array<string, mixed>, room: ?string}}  $item
     */
    private function write(TurnWorld $world, string $member, array $item): void
    {
        $proposal = $item['proposal'] === null ? null : $this->seeds->raise($world, $item['proposal'], $member);

        try {
            $result = $this->conversation->append(Actor::system($world->companyId), new AppendEntry((string) Str::uuid7(), $member, $item['kind'], $item['body'], proposalId: $proposal));
        } catch (Rejection $rejected) {
            throw new RuntimeException("Změnu z `fixtures.changes` nešlo zapsat: {$rejected->getMessage()}", previous: $rejected);
        }
        if (! $result->ok()) {
            throw new RuntimeException("Změnu z `fixtures.changes` nešlo zapsat: {$result->reason}");
        }
    }

    /**
     * @return array{at: ?CarbonImmutable, kind: string, body: array<string, mixed>, proposal: ?array{type: string, payload: array<string, mixed>, room: ?string}}
     */
    private static function item(mixed $config): array
    {
        $item = Shape::map($config, 'fixtures.changes', ['at', 'kind', 'body', 'proposal']);
        $proposal = array_key_exists('proposal', $item) ? ProposalSeeds::parse($item['proposal'], 'fixtures.changes.proposal') : null;

        return [
            'at' => SeedTime::parse($item['at'] ?? null, 'fixtures.changes.at'),
            'kind' => $proposal === null ? Shape::string($item['kind'] ?? null, 'fixtures.changes.kind') : ProposalRefKind::NAME,
            'body' => $proposal === null ? Shape::map(SeedTime::fill($item['body'] ?? null), 'fixtures.changes.body') : [],
            'proposal' => $proposal,
        ];
    }
}
