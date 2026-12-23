<?php

namespace App\Domain\People\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\PersonalInput;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro záznamy příkazů, které zapsaly jeho jméno, kontakty a fakturační údaje (#1570, ADR 0040). Člověka
 * samého a jeho identifikátory vyprázdní jádro ({@see ErasePerson}); tady zmizí tytéž údaje ze vstupů a výsledků příkazů.
 * Která pole to jsou, říká příkaz ({@see PersonalInput}).
 *
 * Příkaz se k člověku pozná podle `personId` ve vstupu. Založení ho má až ve výsledku (`person_id`) a pokus zapsat jeho
 * kontakt někomu jinému ho jmenuje v odmítnutí jako vlastníka (`owner_person_id`, {@see IdentifierTaken}). Odmítnuté
 * založení, které nejmenuje nikoho, se rediguje vždy: nikdo z něj nevznikl a nejde poznat, čí jméno nese.
 */
final readonly class PeopleErasureStep implements ErasureStep
{
    /**
     * Příkazy, které člověka jmenují ve vstupu: cesta k jeho ID a pole výsledku s jeho údaji.
     *
     * @var array<class-string<PersonalInput>, array{person: string, result: list<string>}>
     */
    private const array PERSON_COMMANDS = [
        AddPersonIdentifier::class => ['person' => 'personId', 'result' => []],
        NamePerson::class => ['person' => 'personId', 'result' => ['before', 'after']],
        RecordPersonNameForms::class => ['person' => 'personId', 'result' => []],
        RecordUnverifiedContact::class => ['person' => 'personId', 'result' => ['previous_name', 'added']],
        RemovePersonIdentifier::class => ['person' => 'personId', 'result' => []],
        SetPersonBillingDetails::class => ['person' => 'personId', 'result' => []],
        SetSignedPersonBillingDetails::class => ['person' => 'change.personId', 'result' => []],
    ];

    public function name(): string
    {
        return 'people';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $owner = ['owner_person_id' => $personIds];
        foreach (self::PERSON_COMMANDS as $command => $fields) {
            InvocationInput::redact($context, $command, [$fields['person'] => $personIds], $owner, $fields['result']);
        }
        InvocationInput::redact($context, CreatePerson::class, [], ['person_id' => $personIds, ...$owner], unlinked: true);
        InvocationInput::redact($context, ResolveSender::class, [], ['person_id' => $personIds]);
    }
}
