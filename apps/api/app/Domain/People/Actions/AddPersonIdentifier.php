<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Merge\UnmergedPerson;

/**
 * Přidá člověku identifikátor (druhé číslo, e-mail). Identifikátor jiného člověka příkaz
 * odmítne (`identifier_taken` s `owner_person_id`): lidé se slučují jen potvrzením, ne
 * přepsáním čísla. Přidání je množinové, příkaz nenese očekávanou verzi (ADR 0038).
 * Stejná hodnota mezi neověřenými kontakty člověka (#804) je tím potvrzená a z neověřených zmizí (`confirmed: true` ve výsledku, #1563).
 */
final readonly class AddPersonIdentifier implements Action, CustomerNever, FreeForUser, PersonalInput
{
    public function __construct(
        public string $personId,
        public string $type,
        public string $value,
    ) {}

    public static function personalInput(): array
    {
        return ['value'];
    }

    /**
     * @throws InvalidIdentifier
     * @throws IdentifierTaken
     * @throws Rejection sloučený člověk (`person_merged`)
     */
    public function handle(ActionContext $context): array
    {
        [$identifier] = PersonRecords::lockIdentifiers($context, [app(IdentifierTypes::class)->identify($this->type, $this->value)]);
        $person = UnmergedPerson::lock($this->personId);
        $added = PersonRecords::addIdentifier($context, $person, $identifier);
        $unverified = $person->unverified_contacts ?? [];
        $confirmed = ($unverified[$identifier->type] ?? null) === $identifier->value;
        if ($confirmed) {
            unset($unverified[$identifier->type]);
            $person->unverified_contacts = $unverified === [] ? null : $unverified;
            $person->save();
        }

        if ($added || $confirmed) {
            AggregateVersion::advance($person, $person->version);
        }

        return ['added' => $added, 'version' => $person->version, ...($confirmed ? ['confirmed' => true] : [])];
    }
}
