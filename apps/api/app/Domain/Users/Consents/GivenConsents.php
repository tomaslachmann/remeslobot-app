<?php

namespace App\Domain\Users\Consents;

use App\Domain\Users\DocumentViews\DocumentViews;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\LegalDocuments\TextReference;

/**
 * Co klient při registraci poslal (#177): ke každému souhlasu verzi a otisk znění, které
 * uživatel přijal, a verzi a otisk textů obrazovky registrace ({@see RegistrationScreen}),
 * u kterých souhlasy odškrtl. Platnost posoudí registr {@see Consents::assertGiven()}.
 * Navíc verze a otisky dokumentů k přečtení, které si uživatel na obrazovce registrace
 * otevřel (#178); nejsou to souhlasy, registraci neblokují a zapíší se zvlášť
 * ({@see DocumentViews}).
 */
final readonly class GivenConsents
{
    /**
     * @param  array<string, TextReference>  $consents  znění podle jména souhlasu z registru
     * @param  TextReference|null  $registrationScreen  texty obrazovky registrace; chybí, když je klient neposlal
     * @param  array<string, TextReference>  $viewedDocuments  otevřené dokumenty k přečtení podle jména
     */
    public function __construct(
        public array $consents = [],
        public ?TextReference $registrationScreen = null,
        public array $viewedDocuments = [],
    ) {}

    /** @return list<string> jména daných souhlasů */
    public function names(): array
    {
        return array_keys($this->consents);
    }
}
