<?php

namespace App\Domain\Documents\Corrections;

use App\Domain\Documents\Document;
use App\Domain\Documents\Isdoc\IsdocOriginalReference;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Printing\PrintedDocument;
use LogicException;

/**
 * Vystavený doklad, který doklad opravuje (dobropis fakturu, #54, #1451): jediné místo, odkud ho berou ISDOC
 * ({@see IsdocOriginalReference}) i tisk ({@see PrintedDocument}), takže se shodují. Číslo dává {@see IssuedPayment}
 * stejně jako hlavička vlastního ISDOC opravovaného dokladu. Volá se v kontextu firmy dokladu.
 */
final readonly class CorrectedDocument
{
    private function __construct(
        public string $id,
        public string $type,
        public string $number,
        public string $issueDate,
    ) {}

    /**
     * Doklad, který `$document` opravuje, nebo `null`, když nic neopravuje.
     *
     * @throws LogicException když opravovaný doklad není vystavený
     */
    public static function of(Document $document): ?self
    {
        if ($document->original_document_id === null) {
            return null;
        }
        $original = Document::query()->findOrFail($document->original_document_id);
        $number = IssuedPayment::of($original)->documentNumber;

        return new self($original->id, $original->doc_type, $number, $original->issue_date ?? throw new LogicException('Opravovaný doklad nemá den vystavení.'));
    }
}
