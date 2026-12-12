<?php

namespace App\Domain\Documents\Messages\Issued;

/**
 * Klíč zprávy zákazníkovi s vystavenou fakturou: jedna zpráva na vystavení. Pod ním ji zařadí karta „Vystavit a poslat“
 * a podle něj ji najde příběh dokladu (#1511).
 */
final class IssuedMessageKey
{
    public static function of(string $documentId): string
    {
        return "invoice:{$documentId}:issued_message";
    }
}
