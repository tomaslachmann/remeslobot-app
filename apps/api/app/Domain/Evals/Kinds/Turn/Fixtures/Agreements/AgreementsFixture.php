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
 * `fixtures.agreements`: dohody řemeslníka z `fixtures.member` pro celou firmu (#2442), jak je potvrdil. Druh dohody
 * i rozsah jsou jména z registrů dohod; druh s parametry seed zatím neumí.
 *
 * ```yaml
 * agreements: [{kind: free, scope: company, sentence: 'Balík pro účetní mi nepřipomínej.'}]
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
            $agreement = Shape::map($value, 'fixtures.agreements', ['kind', 'scope', 'sentence']);

            return new AgreeRule(
                Shape::string($agreement['kind'] ?? null, 'fixtures.agreements.kind'),
                Shape::string($agreement['scope'] ?? null, 'fixtures.agreements.scope'),
                null,
                Shape::string($agreement['sentence'] ?? null, 'fixtures.agreements.sentence'),
                RuleOrigin::Sentence->value,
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
