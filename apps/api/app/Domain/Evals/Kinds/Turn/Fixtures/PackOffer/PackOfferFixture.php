<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\PackOffer;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\Subjects\Company\CompanyWorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use Closure;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use RuntimeException;

/**
 * `fixtures.pack_offer`: měsíční balík pro účetní s jedním nákladem je hotový a na jeho nabídku přišel čas (#2442); firma má
 * zapsanou účetní s e-mailem. Případ běží nad firmou. Balík je za předminulý měsíc: první pracovní den po něm už minul,
 * takže podnět `export:{id}:offer`, který založí skládání balíku stejně jako v provozu, je zralý, ať eval běží kterýkoli den.
 *
 * ```yaml
 * pack_offer: true
 * ```
 */
final readonly class PackOfferFixture implements Fixture
{
    public function __construct(private Actions $actions, private Container $container) {}

    public function name(): string
    {
        return 'pack_offer';
    }

    public function opensConversation(): bool
    {
        return true;
    }

    public function prepare(mixed $config): Closure
    {
        if (! Shape::bool($config, 'fixtures.pack_offer', false)) {
            throw new InvalidArgumentException('`fixtures.pack_offer` je `true`: bez balíku ho vynech.');
        }

        return function (TurnWorld $world): void {
            $member = Actor::tradesman($world->companyId, $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.pack_offer` potřebuje řemeslníka z `fixtures.member`.'));
            $month = $world->read(fn () => Company::current()->today()->firstOfMonth()->previous()->firstOfMonth()->previous()->firstOfMonth());
            $this->run($member, new CreatePerson(displayName: 'Jana Účetní', roles: [PersonRole::Accountant], identifiers: [['type' => 'email', 'value' => 'jana.ucetni@example.com']]));
            $this->run($member, new RecordCost(CostOrigin::Spoken, null, null, null, (string) $month, 20000, 'CZK', null, [], 'Parkovné'));
            $export = $this->run($member, new StartExport(ExportKinds::ACCOUNTANT, $month, offer: true))->data['export_id'];
            $this->container->call([new BuildExport($world->companyId, is_string($export) ? $export : throw new RuntimeException('Seed `fixtures.pack_offer`: balík nevznikl.')), 'handle']);
            $world->open(new CompanyWorldSubject($world->companyId));
        };
    }

    private function run(Actor $actor, Action $action): Result
    {
        $result = $this->actions->run($actor, $action);

        return $result->ok() ? $result : throw new RuntimeException("Seed `fixtures.pack_offer` selhal: {$result->reason}");
    }
}
