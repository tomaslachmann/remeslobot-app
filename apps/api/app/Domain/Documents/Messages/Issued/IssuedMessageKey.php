<?php

namespace App\Domain\Documents\Messages\Issued;

/**
 * Klíč zprávy zákazníkovi s vystaveným dokladem druhu `$kind` (faktura, dobropis): jedna zpráva na vystavení. Pod ním
 * ji zařadí karta „Vystavit a poslat“ a podle něj ji najde příběh dokladu (#1511).
 */
final class IssuedMessageKey
{
    public static function of(string $documentId, string $kind = 'invoice'): string
    {
        return "{$kind}:{$documentId}:issued_message";
    }
}
