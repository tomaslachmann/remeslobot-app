<?php

namespace App\Domain\Contacts\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Contacts\Actions\ErasePersonContacts;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Domain\Proposals\PhoneContact\PhoneContactQuestion;
use App\Support\Tenancy\UserContext;

/**
 * Krok výmazu člověka pro kontakty (#236, #296): u každého člena firmy zmizí hashe a soukromá označení čísel člověka,
 * otázky k němu a dřívější vstupy kontaktových akcí ({@see Contacts::forgetPerson()}). Verze synchronizace se posune,
 * aby rozpracovaná stará dávka hash nevrátila. Hashe se počítají z čísel, proto krok běží, dokud je člověk ještě má.
 * Otázky a čísla lidí, kteří se do něj sloučili, mu převedlo už sloučení; jen neověřený telefon mohl zůstat u nich.
 *
 * Kontakty jsou pod RLS člena, proto výmaz běží mimo `UserContext` jednoho z nich: provede ho exekutor schválené karty
 * (konzument událostí). Přímo z HTTP požadavku přihlášeného člena by ve firmě s kolegou skončil výjimkou a nesmazal nic.
 *
 * Totéž samostatně spouští systém akcí {@see ErasePersonContacts}.
 */
final readonly class ContactsErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'contacts';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        Contacts::lock();
        foreach (Contacts::memberIds() as $userId) {
            UserContext::run($userId, function () use ($context, $userId, $person, $personIds): void {
                Contacts::forgetPerson($context, $userId, $person, $personIds);
                Contacts::bump($context, $userId);
            });
        }
        // Zadržené zprávy z jeho čísel a karty, které se na ně ptají: odpověď by vymazaného založila znovu (#238).
        $question = app(PhoneContactQuestion::class);
        foreach (Contacts::numbersToErase($person, $personIds) as $number) {
            Contacts::held()->where('phone', $number)->delete();
            $question->withdraw($number);
        }
    }
}
