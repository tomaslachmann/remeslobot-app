<?php

namespace App\Domain\Users\Consents;

use App\Domain\Users\LegalDocuments\LegalDocument;
use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\ReadableDocument;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\LegalDocuments\RegistrationScreenTexts;
use LogicException;

/**
 * Právní dokumenty, které nový uživatel vidí při registraci, rozdělené podle toho, co s nimi
 * klient udělá (#179): povinné souhlasy odškrtne, u textů obrazovky registrace pošle zpět
 * jejich verzi a otisk a ostatní dokumenty (informace o zpracování údajů) si může otevřít;
 * verzi a otisk otevřených pošle při registraci zpět a server je zapíše (#178).
 * Skupiny skládají registry, jádro jména dokumentů nezná: nový dokument je nový modul
 * a registrace. Je u souhlasů, ne ve sdíleném modulu `LegalDocuments`, aby verzování dokumentů
 * nezáviselo na svém konzumentovi.
 *
 * Moje rozhodnutí (implementace): skupiny kopírují tvar přijetí při registraci (`consents`,
 * `registration_texts`, `documents`), aby klient poslal zpět přesně to, co dostal; ostatní dokumenty jsou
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

    /**
     * Texty obrazovky rozložené na sekce, popisky políček v pořadí registru souhlasů. Políčko
     * pro každý povinný souhlas a pro nic jiného; jinak jsou texty a registr v rozporu, což je
     * chyba nasazení (hlídá test).
     */
    public function screenTexts(): RegistrationScreenTexts
    {
        $texts = $this->registrationScreen->texts();
        $given = array_keys($texts->consentLabels);
        $missing = $this->consents->missingFrom($given);
        $unknown = $this->consents->unknownIn($given);

        if ($missing !== []) {
            throw new LogicException('Texty registrace nemají políčko souhlasu '.implode(', ', $missing).'.');
        }

        if ($unknown !== []) {
            throw new LogicException('Texty registrace mají políčko pro souhlas '.implode(', ', $unknown).', který není v registru.');
        }

        $names = $this->consents->names();
        $labels = array_combine($names, array_map(fn (string $name) => $texts->consentLabels[$name], $names));

        return new RegistrationScreenTexts($texts->title, $texts->explanation, $labels, $texts->note, $texts->submit);
    }

    /**
     * Dokumenty k přečtení: všechny registrované, které nejsou souhlasem ani texty obrazovky.
     * Každý musí jít otevřít ({@see ReadableDocument}); jinak by aplikace neměla text odkazu,
     * což je chyba nasazení (hlídá test).
     *
     * @return list<ReadableDocument>
     */
    public function others(): array
    {
        $grouped = [...$this->consents->names(), $this->registrationScreen->name()];
        $others = array_filter($this->documents->all(), fn (LegalDocument $document) => ! in_array($document->name(), $grouped, true));

        return array_values(array_map(
            fn (LegalDocument $document) => $document instanceof ReadableDocument
                ? $document
                : throw new LogicException("Dokument {$document->name()} není souhlas, texty obrazovky ani dokument k přečtení."),
            $others,
        ));
    }

    /** @return list<string> jména dokumentů k přečtení ({@see others()}) */
    public function otherNames(): array
    {
        return array_map(fn (ReadableDocument $document) => $document->name(), $this->others());
    }
}
