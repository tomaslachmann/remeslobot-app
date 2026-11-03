<?php

namespace App\Domain\Users\DocumentViews;

use App\Domain\Users\LegalDocuments\TextReference;

/**
 * Co klient při registraci poslal o dokumentech k přečtení (#178): které znění obrazovka
 * registrace nabídla odkazem (`documents`) a které si uživatel otevřel (`opened_documents`).
 * Obojí se zapíše u uživatele ({@see DocumentViews}), ne mezi souhlasy, a nic neblokuje.
 */
final readonly class GivenDocuments
{
    /**
     * @param  array<string, TextReference>  $offered  nabídnutá znění podle jména dokumentu
     * @param  array<string, TextReference>  $opened  otevřená znění podle jména dokumentu
     */
    public function __construct(
        public array $offered = [],
        public array $opened = [],
    ) {}
}
