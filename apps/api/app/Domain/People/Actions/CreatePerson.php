<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Events\PersonNameFormsRecorded;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Names\NameForms;
use App\Domain\People\PersonKind;
use App\Domain\People\Roles\PersonRole;

/**
 * Založí člověka s rolemi a identifikátory. Stejné jméno jako u jiného člověka nevadí;
 * identifikátor, který už má někdo jiný, příkaz odmítne (`identifier_taken`) a nevznikne nic.
 * Tvary jména (`$forms`, {@see NameForms}) dodá model, když člověka zakládá z věty řemeslníka (`record_person`, #1563);
 * bez jména nebo neúplné příkaz odmítne (`invalid_name_forms`) a nevznikne nic. Bez nich je doplní job na pozadí.
 */
final readonly class CreatePerson implements Action, CustomerNever, FreeForUser
{
    /**
     * @param  list<PersonRole>  $roles
     * @param  list<array{type: string, value: string}>  $identifiers
     * @param  array<array-key, mixed>  $forms  {@see NameForms::toArray()}; tvar ověří akce
     */
    public function __construct(
        public ?string $displayName = null,
        public PersonKind $kind = PersonKind::Individual,
        public array $roles = [],
        public array $identifiers = [],
        public array $forms = [],
    ) {}

    /**
     * @throws InvalidIdentifier
     * @throws IdentifierTaken
     * @throws Rejection neúplné tvary jména (`invalid_name_forms`)
     */
    public function handle(ActionContext $context): array
    {
        $displayName = trim((string) $this->displayName);
        $forms = $this->forms === [] ? null : (NameForms::storable($displayName) ? NameForms::fromModel($this->forms) : null)
            ?? throw new Rejection('invalid_name_forms', 'Jméno nebo jeho tvary nejsou úplné.');
        $types = app(IdentifierTypes::class);
        $identifiers = PersonRecords::lockIdentifiers($context, array_map(
            fn (array $identifier) => $types->identify($identifier['type'], $identifier['value']),
            $this->identifiers,
        ));

        // TODO(#296): záznam příkazu obsahuje jméno; výmaz musí vyřešit i jeho uchování.
        $person = PersonRecords::create($context, $this->kind, $displayName === '' ? null : $displayName);

        foreach ($this->roles as $role) {
            PersonRecords::addRole($context, $person, $role);
        }
        foreach ($identifiers as $identifier) {
            PersonRecords::addIdentifier($context, $person, $identifier);
        }
        if ($forms !== null) {
            $person->applyNameForms($forms);
            $person->save();
            $context->record(PersonNameFormsRecorded::class, $person->id);
        }

        return ['person_id' => $person->id];
    }
}
