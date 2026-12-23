<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PersonalInput;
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
 * neúplné příkaz odmítne (`invalid_name_forms`) a nevznikne nic; bez jména nemají k čemu patřit a vynechají se. Bez nich je
 * doplní job na pozadí.
 */
final readonly class CreatePerson implements Action, CustomerNever, FreeForUser, PersonalInput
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

    public static function personalInput(): array
    {
        return ['displayName', 'identifiers', 'forms'];
    }

    /**
     * @throws InvalidIdentifier
     * @throws IdentifierTaken
     * @throws Rejection neúplné tvary jména (`invalid_name_forms`, {@see NameForms::forAction()})
     */
    public function handle(ActionContext $context): array
    {
        $displayName = trim((string) $this->displayName);
        $forms = $this->forms === [] || $displayName === '' ? null : NameForms::forAction($this->forms, $displayName);
        $types = app(IdentifierTypes::class);
        $identifiers = PersonRecords::lockIdentifiers($context, array_map(
            fn (array $identifier) => $types->identify($identifier['type'], $identifier['value']),
            $this->identifiers,
        ));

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
