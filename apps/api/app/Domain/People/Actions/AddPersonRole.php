<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Roles\PersonRole;

/**
 * Přidá člověku roli; ostatní role platí dál (zákazník může být i kolega). Přidání je
 * množinové, proto příkaz nenese očekávanou verzi: souběh nic nepřepíše (ADR 0038).
 */
final readonly class AddPersonRole implements Action, CustomerNever, FreeForUser
{
    public function __construct(
        public string $personId,
        public PersonRole $role,
    ) {}

    public function handle(ActionContext $context): array
    {
        $person = UnmergedPerson::lock($this->personId);
        $added = PersonRecords::addRole($context, $person, $this->role);

        if ($added) {
            AggregateVersion::advance($person, $person->version);
        }

        return ['added' => $added, 'version' => $person->version];
    }
}
