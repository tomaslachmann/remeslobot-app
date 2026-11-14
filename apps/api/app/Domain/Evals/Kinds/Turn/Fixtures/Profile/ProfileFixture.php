<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Profile;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Tenancy\CompanyContext;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * `fixtures.profile`: obor a region firmy běhu (#586), jak je zapíše vlastník v aplikaci
 * ({@see SetTradeAndRegion}). Nastavení smí měnit jen vlastník, proto seed potřebuje řemeslníka
 * z `fixtures.member`. Chybějící údaj firma nemá.
 *
 * ```yaml
 * profile: {trade: podlahy, region: Brno a okolí}
 * ```
 */
final readonly class ProfileFixture implements Fixture
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'profile';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $profile = Shape::map($config, 'fixtures.profile', ['trade', 'region']);
        $trade = isset($profile['trade']) ? Shape::string($profile['trade'], 'fixtures.profile.trade') : null;
        $region = isset($profile['region']) ? Shape::string($profile['region'], 'fixtures.profile.region') : null;
        if ($trade === null && $region === null) {
            throw new InvalidArgumentException('`fixtures.profile` nemá obor ani region.');
        }

        return function (TurnWorld $world) use ($trade, $region): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.profile` potřebuje řemeslníka z `fixtures.member`.');
            $version = CompanyContext::run($world->companyId, fn (): int => Company::current()->version);
            $result = $this->actions->run(Actor::tradesman($world->companyId, $member), new SetTradeAndRegion($trade, $region, $version));

            if (! $result->ok()) {
                throw new RuntimeException("Obor a region z `fixtures.profile` nešlo nastavit: {$result->reason}");
            }
        };
    }
}
