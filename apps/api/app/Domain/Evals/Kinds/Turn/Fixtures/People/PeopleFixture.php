<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\People;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * `fixtures.people`: lidé firmy, které parťák zná (jméno, telefon, role; výchozí role zákazník).
 * Zpráva z jejich čísla se k nim přiřadí.
 *
 * ```yaml
 * people:
 *   - {name: Jana Nováková, phone: '+420777123456', roles: [customer]}
 * ```
 */
final readonly class PeopleFixture implements Fixture
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'people';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $people = array_map(self::person(...), Shape::list($config, 'fixtures.people', allowEmpty: false));

        return function (TurnWorld $world) use ($people): void {
            foreach ($people as $person) {
                $result = $this->actions->run(Actor::system($world->companyId), $person);

                if (! $result->ok()) {
                    throw new RuntimeException("Člověka z `fixtures.people` nešlo založit: {$result->reason}");
                }
            }
        };
    }

    private static function person(mixed $value): CreatePerson
    {
        $person = Shape::map($value, 'fixtures.people', ['name', 'phone', 'roles']);
        $roles = array_map(
            fn (string $role) => PersonRole::tryFrom($role) ?? throw new InvalidArgumentException("Neznámá role „{$role}“ v `fixtures.people`."),
            ($person['roles'] ?? null) === null ? ['customer'] : Shape::strings($person['roles'], 'fixtures.people.roles'),
        );

        return new CreatePerson(
            displayName: Shape::optionalString($person['name'] ?? null, 'fixtures.people.name'),
            roles: $roles,
            identifiers: [['type' => 'phone', 'value' => Shape::string($person['phone'] ?? null, 'fixtures.people.phone')]],
        );
    }
}
