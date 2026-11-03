<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;

/**
 * Přidá člověku roli; ostatní role platí dál (zákazník může být i kolega). Přidání je
 * množinové, proto příkaz nenese očekávanou verzi: souběh nic nepřepíše (ADR 0038).
 */
final readonly class AddPersonRole implements Action, ConfirmUntilGranted, CustomerNever
{
    public function __construct(
        public string $personId,
        public PersonRole $role,
    ) {}

    public function handle(ActionContext $context): array
    {
        $person = LockedAggregate::find(Person::class, $this->personId);
        $added = PersonRecords::addRole($context, $person, $this->role);

        if ($added) {
            AggregateVersion::advance($person, $person->version);
        }

        return ['added' => $added, 'version' => $person->version];
    }
}
