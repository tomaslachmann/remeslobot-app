<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Person;

/**
 * Přidá člověku identifikátor (druhé číslo, e-mail). Identifikátor jiného člověka příkaz
 * odmítne (`identifier_taken` s `owner_person_id`): lidé se slučují jen potvrzením, ne
 * přepsáním čísla. Přidání je množinové, příkaz nenese očekávanou verzi (ADR 0038).
 */
final readonly class AddPersonIdentifier implements Action, CustomerNever, FreeForUser
{
    public function __construct(
        public string $personId,
        public string $type,
        public string $value,
    ) {}

    /**
     * @throws InvalidIdentifier
     * @throws IdentifierTaken
     */
    public function handle(ActionContext $context): array
    {
        [$identifier] = PersonRecords::lockIdentifiers($context, [app(IdentifierTypes::class)->identify($this->type, $this->value)]);
        $person = LockedAggregate::find(Person::class, $this->personId);
        $added = PersonRecords::addIdentifier($context, $person, $identifier);

        if ($added) {
            AggregateVersion::advance($person, $person->version);
        }

        return ['added' => $added, 'version' => $person->version];
    }
}
