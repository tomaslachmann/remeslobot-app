<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;
use App\Domain\Users\DocumentViews\DocumentViews;
use App\Domain\Users\LegalDocuments\TextReference;
use LogicException;

/**
 * Přihlášený uživatel si otevřel dokument k přečtení (#342), například informaci o zpracování
 * údajů z účtu. U něj se zapíše otevřené znění s časem ({@see DocumentViews::recordOpened()}),
 * mimo souhlasy. Opakované otevření téhož znění jen posune čas otevření.
 *
 * Moje rozhodnutí (implementace): znění, které nesedí s žádným vydaným, akce odmítne
 * (`unknown_document_text`), místo varování v logu jako u registrace (#178). Registraci zobrazení
 * blokovat nesmí; tady je zápis jediný účel požadavku, a úspěch bez zápisu by chybu klienta
 * schoval. Uživateli to nic nebrání: dokument už má na obrazovce.
 */
final readonly class RecordOpenedDocument implements UserAction
{
    /**
     * @param  string  $name  jméno dokumentu k přečtení (skupina `documents` v `GET /legal-documents`)
     * @param  TextReference  $reference  verze a otisk znění, které aplikace ukázala
     */
    public function __construct(
        public string $name,
        public TextReference $reference,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $userId = $context->actor->id ?? throw new LogicException('Akce potřebuje uživatele.');
        $text = app(DocumentViews::class)->recordOpened($userId, $this->name, $this->reference, now())
            ?? throw new Rejection('unknown_document_text', 'Znění dokumentu nesedí s žádným vydaným. Načti dokument znovu.', [
                'document' => $this->name, 'version' => $this->reference->version,
            ]);

        return ['document' => $this->name, 'version' => $text->version, 'language' => $text->language];
    }
}
