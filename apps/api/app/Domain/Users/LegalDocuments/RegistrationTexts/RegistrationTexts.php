<?php

namespace App\Domain\Users\LegalDocuments\RegistrationTexts;

use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\RegistrationScreen;

/**
 * Krátké texty obrazovky registrace: nadpis, vysvětlení, znění obou políček, informace pod
 * nimi a tlačítko (rozhodnutí zakladatele u #187: „Ano, verzovat“, aby šlo doložit, co přesně
 * uživatel odškrtl). Je to dokument, ne souhlas; mobil (#32) ho načte z `GET /legal-documents` (#179) a při
 * registraci pošle jeho verzi a otisk spolu se souhlasy (#177).
 */
final class RegistrationTexts implements RegistrationScreen
{
    public function name(): string
    {
        return 'registration_texts';
    }

    public function current(): LegalText
    {
        return LegalText::of(__DIR__.'/texts', '2026-11-03.1');
    }
}
