<?php

namespace App\Domain\Users\LegalDocuments\PrivacyNotice;

use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\ReadableDocument;

/**
 * Informace o zpracování osobních údajů uživatele. Je to dokument, ne souhlas: verzuje se
 * a u uživatele se zapíše, kterou verzi viděl (rozhodnutí zakladatele v #163: „Verzovat +
 * zapsat zobrazení“, zápis je #178), do registru souhlasů nepatří. Na obrazovce registrace je
 * pod textem samostatný odkaz, který ji otevře (zakladatel u #178: „Samostatný odkaz pod textem“).
 */
final class PrivacyNotice implements ReadableDocument
{
    public function name(): string
    {
        return 'privacy_notice';
    }

    /** Text odkazu doslova podle zakladatele u #178. */
    public function title(): string
    {
        return 'Zásady ochrany osobních údajů';
    }

    public function current(): LegalText
    {
        return LegalText::of(__DIR__.'/texts', '2026-11-03.1');
    }
}
