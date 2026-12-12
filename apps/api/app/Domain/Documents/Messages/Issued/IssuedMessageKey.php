<?php

namespace App\Domain\Documents\Messages\Issued;

use App\Domain\Documents\Document;

/**
 * Klíč zprávy zákazníkovi s vystaveným dokladem (druh je z dokladu): jedna zpráva na vystavení. Pod ním
 * ji zařadí karta „Vystavit a poslat“ a podle něj ji najde příběh dokladu (#1511).
 */
final class IssuedMessageKey
{
    public static function of(Document $document): string
    {
        return "{$document->doc_type}:{$document->id}:issued_message";
    }
}
