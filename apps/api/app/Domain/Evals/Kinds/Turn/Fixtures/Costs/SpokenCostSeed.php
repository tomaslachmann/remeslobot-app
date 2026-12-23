<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Costs;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use RuntimeException;

/**
 * Zápis nákladu z věty řemeslníka, bez dokladu, akcí {@see RecordCost}: společný pro `fixtures.costs`
 * ({@see CostsFixture}) i `seed_cost` ve zprávách řemeslníka.
 */
final readonly class SpokenCostSeed
{
    public function __construct(private Actions $actions) {}

    /**
     * @param  int|null  $job  pořadí zakázky v `fixtures.jobs`; `null` = režie
     * @param  int  $total  v nejmenší jednotce měny
     */
    public function record(TurnWorld $world, string $member, ?int $job, int $total, string $currency, string $description): void
    {
        $jobId = $job === null ? null : ($world->seeds->id('jobs', $job) ?? throw new RuntimeException("Seed nákladu odkazuje na zakázku {$job}, která v `fixtures.jobs` není."));
        $result = $this->actions->run(Actor::tradesman($world->companyId, $member), new RecordCost(
            CostOrigin::Spoken, null, $jobId, null, null, $total, $currency, null, [], $description,
        ));
        if (! $result->ok()) {
            throw new RuntimeException("Seed nákladu selhal: {$result->reason}");
        }
    }
}
