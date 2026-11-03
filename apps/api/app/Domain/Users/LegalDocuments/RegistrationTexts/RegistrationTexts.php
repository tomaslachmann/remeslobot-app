<?php

namespace App\Domain\Users\LegalDocuments\RegistrationTexts;

use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\RegistrationScreen;
use App\Domain\Users\LegalDocuments\RegistrationScreenTexts;

/**
 * Krátké texty obrazovky registrace: nadpis, vysvětlení, znění obou políček, informace pod
 * nimi a tlačítko (rozhodnutí zakladatele u #187: „Ano, verzovat“, aby šlo doložit, co přesně
 * uživatel odškrtl). Je to dokument, ne souhlas; mobil (#32) ho načte z `GET /legal-documents`
 * (#179) a při registraci pošle jeho verzi a otisk spolu se souhlasy (#177).
 *
 * Verze `2026-11-03.2` má sekce se strojovými klíči ({@see KeyedSections}), aby je aplikace
 * ukázala bez rozkladu podle znění (zakladatel u #179: „Ano, nová verze s klíči“).
 */
final class RegistrationTexts implements RegistrationScreen
{
    public function name(): string
    {
        return 'registration_texts';
    }

    public function current(): LegalText
    {
        return LegalText::of(__DIR__.'/texts', '2026-11-03.2');
    }

    public function texts(): RegistrationScreenTexts
    {
        return KeyedSections::parse($this->current()->content());
    }
}
