<?php

namespace App\Domain\Users\LegalDocuments;

use App\Domain\Users\Consents\Consent;
use App\Domain\Users\Consents\Consents;

/**
 * Právní dokumenty, které nový uživatel vidí při registraci, rozdělené podle toho, co s nimi
 * klient udělá (#179): povinné souhlasy odškrtne, u textů obrazovky registrace je odškrtne
 * a ostatní dokumenty (informace o zpracování údajů) si může přečíst. Skupiny skládají
 * registry, jádro jména dokumentů nezná: nový dokument je nový modul a registrace.
 *
 * Moje rozhodnutí (implementace): skupiny kopírují tvar přijetí při registraci (`consents`,
 * `registration_texts`), aby klient poslal zpět přesně to, co dostal; ostatní dokumenty jsou
 * všechny registrované, které nejsou souhlasem ani texty obrazovky.
 */
final readonly class RegistrationDocuments
{
    public function __construct(
        private LegalDocuments $documents,
        private Consents $consents,
        private RegistrationScreen $registrationScreen,
    ) {}

    /** @return list<Consent> povinné souhlasy, všechny se při registraci musí přijmout */
    public function consents(): array
    {
        return $this->consents->all();
    }

    /** Texty obrazovky registrace; jejich verze a otisk se posílají k přijetí souhlasů. */
    public function registrationScreen(): RegistrationScreen
    {
        return $this->registrationScreen;
    }

    /** @return list<LegalDocument> dokumenty k přečtení, které nejsou souhlasem ani texty obrazovky */
    public function others(): array
    {
        $grouped = [...$this->consents->names(), $this->registrationScreen->name()];

        return array_values(array_filter(
            $this->documents->all(),
            fn (LegalDocument $document) => ! in_array($document->name(), $grouped, true),
        ));
    }
}
