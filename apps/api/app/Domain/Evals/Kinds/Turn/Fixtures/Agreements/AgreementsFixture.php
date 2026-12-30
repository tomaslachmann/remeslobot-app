<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Agreements;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\RuleOrigin;
use Closure;
use RuntimeException;

/**
 * `fixtures.agreements`: dohody řemeslníka z `fixtures.member` (#2538), jak je potvrdil; rozsah bez záznamu, třeba celá firma. Druh a parametry
 * ověří zápis dohody; větu si vynucený druh složí sám.
 *
 * ```yaml
 * agreements: [{kind: activity, scope: company, params: {activity: accountant_pack, enabled: false}}]
 * ```
 */
final readonly class AgreementsFixture implements Fixture
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'agreements';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $agreements = array_map(function (mixed $value): AgreeRule {
            $agreement = Shape::map($value, 'fixtures.agreements', ['kind', 'scope', 'params']);

            return new AgreeRule(
                Shape::string($agreement['kind'] ?? null, 'fixtures.agreements.kind'),
                Shape::string($agreement['scope'] ?? null, 'fixtures.agreements.scope'), null, 'Dohoda z případu.', RuleOrigin::Sentence->value,
                Shape::map($agreement['params'] ?? null, 'fixtures.agreements.params'),
            );
        }, Shape::list($config, 'fixtures.agreements', allowEmpty: false));

        return function (TurnWorld $world) use ($agreements): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.agreements` potřebují řemeslníka z `fixtures.member`.');
            foreach ($agreements as $agreement) {
                $result = $this->actions->run(Actor::tradesman($world->companyId, $member), $agreement);
                if (! $result->ok()) {
                    throw new RuntimeException("Dohoda z `fixtures.agreements` nešla zapsat: {$result->reason}");
                }
            }
        };
    }
}
