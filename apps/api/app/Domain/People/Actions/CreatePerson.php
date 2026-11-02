<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\PersonKind;
use App\Domain\People\Roles\PersonRole;

/**
 * Založí člověka s rolemi a identifikátory. Stejné jméno jako u jiného člověka nevadí,
 * identifikátor, který už má někdo jiný, je konflikt a nevznikne nic.
 */
final readonly class CreatePerson implements Action
{
    /**
     * @param  list<PersonRole>  $roles
     * @param  list<array{type: string, value: string}>  $identifiers
     */
    public function __construct(
        public ?string $displayName = null,
        public PersonKind $kind = PersonKind::Individual,
        public array $roles = [],
        public array $identifiers = [],
    ) {}

    public function handle(ActionContext $context): array
    {
        $types = app(IdentifierTypes::class);
        $identifiers = [];

        foreach ($this->identifiers as $identifier) {
            $normalized = $types->identify($identifier['type'], $identifier['value']);
            $identifiers[PersonRecords::sortKey($normalized)] = $normalized;
        }
        // Zámky identifikátorů v pevném pořadí: dvě akce se stejnými čísly na sebe nečekají křížem.
        ksort($identifiers, SORT_STRING);

        $displayName = trim((string) $this->displayName);
        $person = PersonRecords::create($context, $this->kind, $displayName === '' ? null : $displayName);
        foreach ($this->roles as $role) {
            PersonRecords::addRole($context, $person, $role);
        }
        foreach ($identifiers as $identifier) {
            PersonRecords::addIdentifier($context, $person, $identifier);
        }

        return ['person_id' => $person->id];
    }
}
