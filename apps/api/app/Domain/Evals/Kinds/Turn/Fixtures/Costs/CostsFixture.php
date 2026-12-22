<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Costs;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;
use RuntimeException;

/**
 * `fixtures.costs`: náklady zapsané z věty řemeslníka z `fixtures.member` u zakázek z `fixtures.jobs` (`job` je pořadí
 * zakázky), bez dokladu. Zapisuje je `RecordCost` za řemeslníka. `total` je v haléřích.
 *
 * ```yaml
 * costs:
 *   - {job: 0, description: 'Cesta na zaměření', total: 200000}
 * ```
 */
final readonly class CostsFixture implements Fixture
{
    public function __construct(private Actions $actions) {}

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
            $cost = Shape::map($value, 'fixtures.costs', ['job', 'description', 'total']);
            $job = $cost['job'] ?? null;
            $total = $cost['total'] ?? null;

            return [
                'job' => is_int($job) ? $job : throw new \InvalidArgumentException('`fixtures.costs.job` musí být pořadí zakázky.'),
                'description' => Shape::string($cost['description'] ?? null, 'fixtures.costs.description'),
                'total' => is_int($total) && $total > 0 ? $total : throw new \InvalidArgumentException('`fixtures.costs.total` musí být kladná částka v haléřích.'),
            ];
        }, Shape::list($config, 'fixtures.costs', allowEmpty: false));

        return function (TurnWorld $world) use ($costs): void {
            $worker = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.costs` potřebují řemeslníka z `fixtures.member`.');

            foreach ($costs as $cost) {
                $job = $world->seeds->id('jobs', $cost['job']) ?? throw new RuntimeException("Náklad z `fixtures.costs` odkazuje na zakázku {$cost['job']}, která v `fixtures.jobs` není.");
                $result = $this->actions->run(Actor::tradesman($world->companyId, $worker), new RecordCost(CostOrigin::Spoken, null, $job, null, null, $cost['total'], 'CZK', null, [], $cost['description']));
                if (! $result->ok()) {
                    throw new RuntimeException("Náklad z `fixtures.costs` nešlo zapsat: {$result->reason}");
                }
            }
        };
    }
}
