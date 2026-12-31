<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Costs;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;
use RuntimeException;

/**
 * `fixtures.costs`: náklady zapsané z věty řemeslníka z `fixtures.member` u zakázek z `fixtures.jobs` (`job` je pořadí
 * zakázky), bez dokladu ({@see SpokenCostSeed}). `total` je v haléřích. Rozhovor řemeslníka neotevírá,
 * to dělá `seed_cost` v `fixtures.tradesman_messages`.
 *
 * ```yaml
 * costs:
 *   - {job: 0, description: 'Cesta na zaměření', total: 200000}
 * ```
 */
final readonly class CostsFixture implements Fixture
{
    public function __construct(private SpokenCostSeed $seed) {}

    public function name(): string
    {
        return 'costs';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $costs = array_map(function (mixed $value): array {
            $cost = Shape::map($value, 'fixtures.costs', ['job', 'description', 'total', 'at']);

            return [
                'job' => Shape::int($cost['job'] ?? null, 'fixtures.costs.job', 0) ?? throw Shape::invalid('fixtures.costs.job', null, 'pořadí zakázky'),
                'description' => Shape::string($cost['description'] ?? null, 'fixtures.costs.description'),
                'total' => Shape::int($cost['total'] ?? null, 'fixtures.costs.total', 1) ?? throw Shape::invalid('fixtures.costs.total', null, 'kladná částka v haléřích'),
                'at' => SeedTime::parse($cost['at'] ?? null, 'fixtures.costs.at'),
            ];
        }, Shape::list($config, 'fixtures.costs', allowEmpty: false));

        return function (TurnWorld $world) use ($costs): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.costs` potřebují řemeslníka z `fixtures.member`.');
            foreach ($costs as $cost) {
                SeedTime::during($cost['at'], fn () => $this->seed->record($world, $member, $cost['job'], $cost['total'], 'CZK', $cost['description']));
            }
        };
    }
}
