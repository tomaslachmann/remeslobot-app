<?php

namespace App\Domain\Rules;

use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;

/**
 * Pro koho se ptáme, která dohoda platí ({@see RulesInEffect}): člověk s rolemi a skupinami,
 * případně zakázka. Firemní dohoda platí pro každého, i pro prázdný cíl.
 */
final readonly class RuleTarget
{
    public ?string $personId;

    public ?string $jobId;

    /**
     * @param  list<PersonRole>  $roles
     * @param  list<PersonGroup>  $groups
     */
    public function __construct(
        ?string $personId = null,
        ?string $jobId = null,
        public array $roles = [],
        public array $groups = [],
    ) {
        $this->personId = $personId === null ? null : strtolower($personId);
        $this->jobId = $jobId === null ? null : strtolower($jobId);
    }

    /**
     * Cíl pro zákazníka `$person` s jeho rolemi; bez člověka (skryté číslo) platí jen dohody firmy.
     * TODO(#260): skupiny (část b2); pak sem přejdou i cíle, které role skládají samy (`RoomDossier`, `JobDossier`,
     * `CustomerAgreements`).
     */
    public static function forCustomer(?Person $person): self
    {
        return $person === null ? new self : new self($person->id, roles: array_values($person->roles->map(fn (RoleAssignment $role) => $role->role)->all()));
    }
}
