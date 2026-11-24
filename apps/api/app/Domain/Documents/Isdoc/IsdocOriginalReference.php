<?php

namespace App\Domain\Documents\Isdoc;

use App\Domain\Documents\Corrections\CorrectedDocument;
use App\Domain\Documents\Document;
use LogicException;
use XMLWriter;

/**
 * Odkaz na opravovaný doklad v ISDOC 6.0.2 (`OriginalDocumentReferences`, #54): dobropis nese číslo, den vystavení
 * a UUID faktury, kterou opravuje. Doklad, který nic neopravuje, odkaz nemá. Opravovaný doklad bere
 * z {@see CorrectedDocument} stejně jako tisk, takže se shodují.
 */
final class IsdocOriginalReference
{
    /** @throws LogicException když opravovaný doklad není vystavený */
    public static function write(XMLWriter $xml, Document $document): void
    {
        $original = CorrectedDocument::of($document);
        if ($original === null) {
            return;
        }
        $xml->startElement('OriginalDocumentReferences');
        $xml->startElement('OriginalDocumentReference');
        $xml->writeElement('ID', $original->number);
        $xml->writeElement('IssueDate', $original->issueDate);
        $xml->writeElement('UUID', strtoupper($original->id));
        $xml->endElement();
        $xml->endElement();
    }
}
