<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Outbound\QueuedForPerson;

/**
 * Odebere člověku identifikátor (špatné číslo, starý e-mail, #1566). Oprava čísla je odebrání a přidání
 * ({@see AddPersonIdentifier}); přidat nové napřed a staré odebrat potom nenechá člověka ani chvíli bez kontaktu.
 * Odebrání je množinové jako přidání, příkaz nenese očekávanou verzi (ADR 0038). Identifikátor, který člověk
 * nemá (ani cizí), nic nezmění (`removed: false`).
 *
 * Co zůstává: příchozí zprávy z odebraného čísla zůstanou v místnosti, jen přestanou ukazovat na identifikátor
 * (odpověď už na něj nejde). Další zpráva z něj tohoto člověka nenajde: párování odesílatele ({@see ResolveSender})
 * založí nového člověka s rolí zákazník a tímto číslem (soukromé číslo z telefonu ne). Neověřené kontakty, zákaz
 * kontaktu ani kontakty z telefonu se nemění.
 *
 * Odmítnutí `identifier_awaited`: na člověka čeká odchozí zpráva kanálu tohoto druhu a jiný identifikátor
 * téhož druhu nemá, zpráva by neměla kam odejít. Poslední kontakt bez čekající zprávy odebrat jde.
 */
final readonly class RemovePersonIdentifier implements Action, CustomerNever, FreeForUser, PersonalInput
{
    public const string AWAITED = 'identifier_awaited';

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
     * @throws Rejection sloučený člověk (`person_merged`), čekající zpráva (`identifier_awaited`)
     */
    public function handle(ActionContext $context): array
    {
        [$identifier] = PersonRecords::lockIdentifiers($context, [app(IdentifierTypes::class)->identify($this->type, $this->value)]);
        $person = UnmergedPerson::lock($this->personId);
        $sameType = $person->identifiers()->where('type', $identifier->type)->get();
        $removed = $sameType->firstWhere('value_normalized', $identifier->value);
        if ($removed === null) {
            return ['removed' => false, 'version' => $person->version];
        }
        if ($sameType->count() === 1 && app(QueuedForPerson::class)->awaits($context->companyId(), $person->id, $identifier->type)) {
            throw new Rejection(self::AWAITED, 'Na tento kontakt čeká odchozí zpráva a jiný kontakt toho druhu člověk nemá.', ['type' => $identifier->type]);
        }

        PersonRecords::removeIdentifier($context, $person, $removed);
        AggregateVersion::advance($person, $person->version);

        return ['removed' => true, 'version' => $person->version];
    }
}
