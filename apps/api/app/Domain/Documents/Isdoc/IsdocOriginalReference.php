<?php

namespace App\Domain\Documents\Isdoc;

use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use LogicException;
use XMLWriter;

/**
 * Odkaz na opravovaný doklad v ISDOC 6.0.2 (`OriginalDocumentReferences`, #54): dobropis nese číslo, den vystavení
 * a UUID faktury, kterou opravuje. Doklad, který nic neopravuje, odkaz nemá. Číslo opravovaného dokladu bere
 * z {@see IssuedPayment} stejně jako hlavička jeho vlastního ISDOC, takže se shodují.
 */
final class IsdocOriginalReference
{
    /** @throws LogicException když opravovaný doklad není vystavený */
    public static function write(XMLWriter $xml, Document $document): void
    {
        if ($document->original_document_id === null) {
            return;
        }
        $original = Document::query()->findOrFail($document->original_document_id);
        $xml->startElement('OriginalDocumentReferences');
        $xml->startElement('OriginalDocumentReference');
        $xml->writeElement('ID', IssuedPayment::of($original)->documentNumber);
        $xml->writeElement('IssueDate', (string) $original->issue_date);
        $xml->writeElement('UUID', strtoupper($original->id));
        $xml->endElement();
        $xml->endElement();
    }
}
