<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\PersonKind;
use App\Domain\People\Roles\PersonRole;

/**
 * Založí člověka s rolemi a identifikátory. Stejné jméno jako u jiného člověka nevadí;
 * identifikátor, který už má někdo jiný, příkaz odmítne (`identifier_taken`) a nevznikne nic.
 */
final readonly class CreatePerson implements Action, CustomerNever, FreeForUser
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

    /**
     * @throws InvalidIdentifier
     * @throws IdentifierTaken
     */
    public function handle(ActionContext $context): array
    {
        $types = app(IdentifierTypes::class);
        $identifiers = PersonRecords::lockIdentifiers($context, array_map(
            fn (array $identifier) => $types->identify($identifier['type'], $identifier['value']),
            $this->identifiers,
        ));

        // TODO(#296): záznam příkazu obsahuje jméno; výmaz musí vyřešit i jeho uchování.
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
