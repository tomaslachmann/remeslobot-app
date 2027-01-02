<?php

namespace App\Domain\Documents\Messages\Issued;

use App\Domain\Documents\Document;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Klíč zprávy zákazníkovi s vystaveným dokladem (druh je z dokladu): jedna zpráva na vystavení. Pod ním
 * ji zařadí karta „Vystavit a poslat“ a podle něj ji najde příběh dokladu (#1511). Opětovné poslání (#1512) má
 * klíč z karty „Poslat znovu?“ ({@see self::resend()}): týž souhlas zprávu podruhé nezařadí, nová karta je nová zpráva.
 * Tvar klíče zná jen tahle třída: doklad z klíče čte {@see self::documentId()} (předmět e-mailu, #2007).
 */
final class IssuedMessageKey
{
    private const string SUFFIX = 'issued_message';

    public static function of(Document $document): string
    {
        return "{$document->doc_type}:{$document->id}:".self::SUFFIX;
    }

    /**
     * ID dokladu z klíče zprávy `$key` po vystavení i z klíče opětovného poslání; `null`, když klíč není klíčem zprávy
     * s dokladem.
     */
    public static function documentId(string $key): ?string
    {
        $parts = explode(':', $key);

        return count($parts) >= 3 && $parts[2] === self::SUFFIX && Str::isUuid($parts[1]) ? $parts[1] : null;
    }

    /** Klíč zprávy, kterou doklad `$document` posílá znovu karta `$cardId`: jedna zpráva na kartu. */
    public static function resend(Document $document, string $cardId): string
    {
        return self::resendPrefix($document).$cardId;
    }

    /**
     * Má zákazník zprávu s dokladem `$document`, první nebo opětovnou, nebo mu teprve odejde? Čte ve firmě volajícího.
     */
    public static function onItsWay(Document $document): bool
    {
        return RoomMessage::kept()->where(fn (Builder $query) => $query->where('idempotency_key', self::of($document))
            ->orWhere('idempotency_key', 'like', addcslashes(self::resendPrefix($document), '\\%_').'%'))->exists();
    }

    /** Společný začátek klíčů všech opětovných poslání dokladu `$document`, podle něj je najde příběh dokladu. */
    public static function resendPrefix(Document $document): string
    {
        return self::of($document).':resend:';
    }
}
