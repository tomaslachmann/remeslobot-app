<?php

namespace App\Domain\CustomerPortal\Sharing\Documents;

use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Sharing\SharedRecord;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Documents\Types\SentToCustomer;

/**
 * Vystavený doklad (faktura, dobropis), který se zákazníkovi posílá zprávou s odkazem do portálu ({@see SentToCustomer}):
 * odkaz zakázky dokladu, u dokladu bez zakázky odkaz na jeho člověka, stejně jako zpráva po vystavení
 * ({@see PortalMessageRecipient::ofDocument()}). Koncept stránka portálu neukazuje.
 */
final readonly class SharedDocument implements SharedRecord
{
    public function __construct(private DocumentTypes $types) {}

    public function recipient(string $id): ?PortalMessageRecipient
    {
        $document = Document::query()->whereKey($id)->where('state', Document::ISSUED)->first();

        return $document !== null && $this->types->get($document->doc_type) instanceof SentToCustomer ? PortalMessageRecipient::ofDocument($document) : null;
    }
}
