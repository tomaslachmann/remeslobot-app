<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\PersonKind;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;

/**
 * Přiřadí příchozí zprávu nebo hovor člověku podle identifikátoru odesílatele. Páruje jen
 * přesnou shodou: známý identifikátor vrátí jeho člověka v jakékoli roli, neznámý založí
 * nového člověka v roli `newPersonRole` (výchozí zákazník; kontaktní osoba, která píše za
 * zákazníka, vznikne bez role, protože zákazníkem není). Souběžné zprávy z téhož neznámého čísla založí jednoho.
 * Neplatné nebo skryté číslo příkaz odmítne (`invalid_identifier`) a nikoho nezaloží.
 *
 * Příjem zprávy (`Rooms\Inbox`, i hovor z #45) volá dvě akce za sebou, ne vnořené (agregát
 * = jedna transakce, ADR 0038): nejdřív tuto, pak příjem zprávy s vráceným `person_id`. Před
 * párováním `Rooms\Senders\SenderIdentification` odfiltruje čísla řemeslníka a jeho lidí
 * i soukromé kontakty (filtry `Rooms\Screening`, moduly přidá #44): jinak by z nich vznikl
 * zákazník.
 */
final readonly class ResolveSender implements Action, CustomerNever, FreeForUser, PersonalInput
{
    public function __construct(
        public string $type,
        public string $value,
        public ?PersonRole $newPersonRole = PersonRole::Customer,
    ) {}

    public static function personalInput(): array
    {
        return ['value'];
    }

    /**
     * @throws InvalidIdentifier
     * @throws IdentifierTaken
     */
    public function handle(ActionContext $context): array
    {
        [$identifier] = PersonRecords::lockIdentifiers($context, [app(IdentifierTypes::class)->identify($this->type, $this->value)]);

        if (($known = app(PersonLookup::class)->find($identifier)) !== null) {
            return ['person_id' => $known->id, 'created' => false];
        }

        $person = PersonRecords::create($context, PersonKind::Individual, null);
        if ($this->newPersonRole !== null) {
            PersonRecords::addRole($context, $person, $this->newPersonRole);
        }
        PersonRecords::addIdentifier($context, $person, $identifier);

        return ['person_id' => $person->id, 'created' => true];
    }
}
