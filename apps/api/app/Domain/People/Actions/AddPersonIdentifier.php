<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Person;

/**
 * Přidá člověku identifikátor (druhé číslo, e-mail). Když identifikátor patří jinému
 * člověku, je to konflikt: lidé se slučují jen potvrzením, ne přepsáním čísla.
 */
final readonly class AddPersonIdentifier implements Action
{
    public function __construct(
        public string $personId,
        public string $type,
        public string $value,
    ) {}

    public function handle(ActionContext $context): array
    {
        $identifier = app(IdentifierTypes::class)->identify($this->type, $this->value);
        $person = Person::query()->lockForUpdate()->findOrFail($this->personId);
        $added = PersonRecords::addIdentifier($context, $person, $identifier);

        if ($added) {
            AggregateVersion::advance($person, $person->version);
        }

        return ['added' => $added, 'version' => $person->version];
    }
}
