<?php

namespace App\Domain\Users\LegalDocuments;

use App\Domain\Users\UsersServiceProvider;
use App\Support\Registry\Named;

/**
 * Právní dokument, který uživatel vidí při registraci (#176): texty souhlasů (`Consent`),
 * informace o zpracování údajů a krátké texty obrazovky registrace. Verze a otisky znění řeší pro všechny jeden sdílený modul
 * ({@see LegalText}, {@see PublishedTexts}). Všechny dokumenty jsou v registru
 * {@see LegalDocuments} pod {@see UsersServiceProvider::LEGAL_DOCUMENTS}, souhlasy navíc
 * v registru souhlasů.
 *
 * Nová verze: nový soubor `<verze>.<jazyk>.md` vedle starých, nová verze v modulu
 * ({@see current()}) a `php artisan legal-texts:record`, který zapíše její otisk.
 */
interface LegalDocument extends Named
{
    /**
     * Znění, které aplikace právě ukazuje: verze a cesta k souboru. Stará znění zůstávají
     * ve stejné složce ({@see LegalText::allIn()}).
     */
    public function current(): LegalText;
}
