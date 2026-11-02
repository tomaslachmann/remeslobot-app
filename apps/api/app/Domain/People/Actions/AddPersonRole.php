<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;

/**
 * Přidá člověku roli; ostatní role platí dál (zákazník může být i kolega). Přidání je
 * množinové, proto příkaz nenese očekávanou verzi: souběh nic nepřepíše.
 */
final readonly class AddPersonRole implements Action
{
    public function __construct(
        public string $personId,
        public PersonRole $role,
    ) {}

    public function handle(ActionContext $context): array
    {
        $person = Person::query()->lockForUpdate()->findOrFail($this->personId);
        $added = PersonRecords::addRole($context, $person, $this->role);

        if ($added) {
            AggregateVersion::advance($person, $person->version);
        }

        return ['added' => $added, 'version' => $person->version];
    }
}
