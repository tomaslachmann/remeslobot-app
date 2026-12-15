<?php

namespace App\Domain\Documents\Messages\Issued\Subject;

use App\Domain\CustomerPortal\Messages\Subject\PortalTemplateSubject;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Rooms\RoomMessage;

/**
 * Předmět e-mailu se zprávou s vystaveným dokladem (#2007): druh dokladu ({@see self::word()}) a jeho číslo, jak je na
 * dokladu ({@see IssuedPayment::numberOf()}, ADR 0048), `„Faktura 2026000015“`. Doklad je z klíče zprávy
 * ({@see IssuedMessageKey::documentId()}), po vystavení i při opětovném poslání. Když doklad z klíče nevyjde (cizí klíč,
 * doklad jiné firmy, doklad není vystavený), předmět je jen druh dokladu. Název zakázky zpráva o dokladu nenese
 * ({@see PortalTemplateSubject}).
 */
abstract readonly class IssuedDocumentSubject extends PortalTemplateSubject
{
    /** Druh dokladu v předmětu (`„Faktura“`). */
    abstract protected function word(): string;

    protected function what(RoomMessage $message): string
    {
        $number = self::number($message->idempotency_key);

        return $number === null ? $this->word() : "{$this->word()} {$number}";
    }

    /** Číslo vystaveného dokladu z klíče zprávy `$key`; `null`, když doklad z klíče nevyjde. */
    private static function number(?string $key): ?string
    {
        $id = $key === null ? null : IssuedMessageKey::documentId($key);
        $document = $id === null ? null : Document::query()->find($id);

        return $document === null ? null : IssuedPayment::numberOf($document);
    }
}
