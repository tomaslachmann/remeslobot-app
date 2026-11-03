<?php

namespace App\Domain\Users\Consents;

use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\LegalDocuments\TextReference;

/**
 * Co klient při registraci poslal (#177): ke každému souhlasu verzi a otisk znění, které
 * uživatel přijal, a verzi a otisk textů obrazovky registrace ({@see RegistrationScreen}),
 * u kterých souhlasy odškrtl. Platnost posoudí registr {@see Consents::assertGiven()}.
 */
final readonly class GivenConsents
{
    /**
     * @param  array<string, TextReference>  $consents  znění podle jména souhlasu z registru
     * @param  TextReference|null  $registrationScreen  texty obrazovky registrace; chybí, když je klient neposlal
     */
    public function __construct(
        public array $consents = [],
        public ?TextReference $registrationScreen = null,
    ) {}

    /** @return list<string> jména daných souhlasů */
    public function names(): array
    {
        return array_keys($this->consents);
    }
}
