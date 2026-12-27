<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Agreements;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use Closure;
use RuntimeException;

/**
 * `fixtures.agreements`: volné dohody řemeslníka z `fixtures.member` pro celou firmu (#2442), jak je potvrdil: věta, kterou
 * se Bára řídí a kterou dostane ve složce.
 *
 * ```yaml
 * agreements: ['Balík pro účetní mi nepřipomínej.']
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
        $sentences = array_map(fn (mixed $sentence) => Shape::string($sentence, 'fixtures.agreements'), Shape::list($config, 'fixtures.agreements', allowEmpty: false));

        return function (TurnWorld $world) use ($sentences): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.agreements` potřebují řemeslníka z `fixtures.member`.');
            foreach ($sentences as $sentence) {
                $result = $this->actions->run(Actor::tradesman($world->companyId, $member), new AgreeRule(FreeKind::NAME, CompanyScopeType::NAME, null, $sentence, RuleOrigin::Sentence->value));
                if (! $result->ok()) {
                    throw new RuntimeException("Dohoda z `fixtures.agreements` nešla zapsat: {$result->reason}");
                }
            }
        };
    }
}
