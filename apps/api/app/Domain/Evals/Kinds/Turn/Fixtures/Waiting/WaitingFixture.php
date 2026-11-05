<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Waiting;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;
use RuntimeException;

/**
 * `fixtures.waiting`: návrhy, které na řemeslníka čekají a mezi změnami nejsou: starší než Minule,
 * nebo z místnosti zákazníka ({@see ProposalSeeds}). Ve větě se počítají. Nové návrhy v rozhovoru
 * jsou ve `fixtures.changes`.
 *
 * ```yaml
 * waiting:
 *   - {at: '-12 days 10:00', proposal: {type: notice, payload: {text: Zaplatila Benešová.}}}
 * ```
 */
final readonly class WaitingFixture implements Fixture
{
    public function __construct(private ProposalSeeds $seeds) {}

    public function name(): string
    {
        return 'waiting';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $proposals = array_map(function (mixed $item): array {
            $item = Shape::map($item, 'fixtures.waiting', ['at', 'proposal']);

            return [SeedTime::parse($item['at'] ?? null, 'fixtures.waiting.at'), ProposalSeeds::parse($item['proposal'] ?? null, 'fixtures.waiting.proposal')];
        }, Shape::list($config, 'fixtures.waiting', allowEmpty: false));

        return function (TurnWorld $world) use ($proposals): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.waiting` potřebují řemeslníka z `fixtures.member`.');

            foreach ($proposals as [$at, $proposal]) {
                SeedTime::during($at, fn () => $this->seeds->raise($world, $proposal, $member));
            }
        };
    }
}
