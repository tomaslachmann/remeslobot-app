<?php

namespace App\Domain\Users\LegalDocuments\PrivacyNotice;

use App\Domain\Users\LegalDocuments\LegalDocument;
use App\Domain\Users\LegalDocuments\LegalText;

/**
 * Informace o zpracování osobních údajů uživatele. Je to dokument, ne souhlas: verzuje se
 * a u uživatele se zapíše, kterou verzi viděl (rozhodnutí zakladatele v #163: „Verzovat +
 * zapsat zobrazení“, zápis je #178), do registru souhlasů nepatří.
 */
final class PrivacyNotice implements LegalDocument
{
    public function name(): string
    {
        return 'privacy_notice';
    }

    public function current(): LegalText
    {
        return LegalText::of(__DIR__.'/texts', '2026-11-03.1');
    }
}
