<?php

namespace App\Domain\Rules;

use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Groups\PersonGroups;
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
     * Cíl pro zákazníka `$person` s jeho rolemi a skupinami ({@see PersonGroups}), případně u zakázky `$jobId`; bez
     * člověka (skryté číslo) platí jen dohody firmy a zakázky. Jediné místo, kde se cíl zákazníka skládá (#260 b2):
     * složka místnosti i zakázky, dohody v tahu zákazníka i zastavení zprávy. Čte ve firmě volajícího.
     */
    public static function forCustomer(?Person $person, ?string $jobId = null): self
    {
        return $person === null ? new self(jobId: $jobId) : new self(
            $person->id,
            $jobId,
            array_values($person->roles->map(fn (RoleAssignment $role) => $role->role)->all()),
            PersonGroups::of($person),
        );
    }

    /** Týž cíl u zakázky `$jobId`: role a skupiny se nepočítají znovu. */
    public function forJob(string $jobId): self
    {
        return new self($this->personId, $jobId, $this->roles, $this->groups);
    }
}
