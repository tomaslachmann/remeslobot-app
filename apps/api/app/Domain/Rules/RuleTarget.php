<?php

namespace App\Domain\Rules;

use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Roles\PersonRole;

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
}
