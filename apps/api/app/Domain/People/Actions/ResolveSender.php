<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\PersonKind;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;

/**
 * Přiřadí příchozí zprávu nebo hovor člověku podle identifikátoru odesílatele. Páruje jen
 * přesnou shodou: známý identifikátor vrátí jeho člověka v jakékoli roli, neznámý založí
 * nového člověka v roli zákazníka. Souběžné zprávy z téhož neznámého čísla založí jednoho.
 */
final readonly class ResolveSender implements Action
{
    public function __construct(
        public string $type,
        public string $value,
    ) {}

    public function handle(ActionContext $context): array
    {
        $identifier = app(IdentifierTypes::class)->identify($this->type, $this->value);
        PersonRecords::lockIdentifier($context, $identifier);

        if (($known = app(PersonLookup::class)->find($identifier)) !== null) {
            return ['person_id' => $known->id, 'created' => false];
        }

        $person = PersonRecords::create($context, PersonKind::Individual, null);
        PersonRecords::addRole($context, $person, PersonRole::Customer);
        PersonRecords::addIdentifier($context, $person, $identifier);

        return ['person_id' => $person->id, 'created' => true];
    }
}
