<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Activities;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Activities\OptionalActivities;
use App\Domain\Rules\Activities\OptionalActivity;
use App\Domain\Rules\RuleOrigin;
use Closure;
use RuntimeException;

/**
 * `fixtures.activities`: dohody řemeslníka z `fixtures.member` o všech volitelných činnostech registru (#2540). Zapnuté jsou
 * všechny kromě vyjmenovaných v `off`, ty vypíná. Případ se tak s novou činností nemění.
 *
 * ```yaml
 * activities: {off: [learned_week]}
 * ```
 */
final readonly class ActivitiesFixture implements Fixture
{
    public function __construct(private Actions $actions, private OptionalActivities $activities) {}

    public function name(): string
    {
        return 'activities';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $off = Shape::strings(Shape::map($config, 'fixtures.activities', ['off'])['off'] ?? null, 'fixtures.activities.off');
        // Překlep spadne při načtení případu.
        array_walk($off, fn (string $name) => $this->activities->get($name));

        return function (TurnWorld $world) use ($off): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.activities` potřebují řemeslníka z `fixtures.member`.');
            foreach ($this->activities->all() as $activity) {
                $this->agree($world, $member, $activity, ! in_array($activity->name(), $off, true));
            }
        };
    }

    private function agree(TurnWorld $world, string $member, OptionalActivity $activity, bool $enabled): void
    {
        $result = $this->actions->run(Actor::tradesman($world->companyId, $member), new AgreeRule(
            'activity', 'company', null, $activity->sentence($enabled), RuleOrigin::Sentence->value, ['activity' => $activity->name(), 'enabled' => $enabled],
        ));
        if (! $result->ok()) {
            throw new RuntimeException("Dohoda z `fixtures.activities` nešla zapsat: {$result->reason}");
        }
    }
}
