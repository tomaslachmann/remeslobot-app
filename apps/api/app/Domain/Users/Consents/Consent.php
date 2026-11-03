<?php

namespace App\Domain\Users\Consents;

use App\Domain\Users\LegalDocuments\LegalDocument;
use App\Domain\Users\UsersServiceProvider;

/**
 * Povinný souhlas při registraci (#13). Každý je modul v podsložce `Consents` registrovaný
 * pod {@see UsersServiceProvider::CONSENTS}; registrace vyžaduje všechny registrované.
 * Je to právní dokument: aktuální znění (verze a cesta k souboru) vrací
 * {@see LegalDocument::current()}. Ukládá se jméno a verze znění, se kterou uživatel
 * souhlasil (`user_consents`).
 */
interface Consent extends LegalDocument {}
