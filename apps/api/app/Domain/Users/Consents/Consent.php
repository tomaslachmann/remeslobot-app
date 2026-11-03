<?php

namespace App\Domain\Users\Consents;

use App\Domain\Users\LegalDocuments\LegalDocument;
use App\Domain\Users\UsersServiceProvider;

/**
 * Povinný souhlas při registraci (#13). Každý je modul v podsložce `Consents` registrovaný
 * pod {@see UsersServiceProvider::CONSENTS}; registrace vyžaduje všechny registrované.
 * Je to právní dokument: aktuální znění (verze a cesta k souboru) vrací
 * {@see LegalDocument::current()}. K přijetí se ukládá jméno, verze, otisk a jazyk znění,
 * čas a verze a otisk textů obrazovky registrace (`user_consents`, #177).
 */
interface Consent extends LegalDocument {}
