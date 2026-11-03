<?php

namespace App\Domain\Users\LegalDocuments;

/**
 * Právní dokument, který si uživatel může v aplikaci otevřít a přečíst (skupina `documents`
 * v `GET /legal-documents`), například informace o zpracování údajů. Není to souhlas ani
 * texty obrazovky registrace. Otevření se u uživatele zapíše (#178).
 */
interface ReadableDocument extends LegalDocument
{
    /**
     * Krátký název pro odkaz nebo tlačítko, které dokument otevře; prostý text, ne Markdown.
     * Aplikace ho nemá natvrdo, dostane ho z API (manažer u #178, Z2).
     *
     * Moje rozhodnutí (implementace): název je u modulu dokumentu, ne ve znění. Není to právní
     * text, nic se k němu nepřijímá, a změna názvu proto není nová verze dokumentu.
     */
    public function title(): string;
}
