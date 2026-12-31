<?php

namespace App\Domain\Quotes\Messages\Sent;

use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;

/**
 * Klíč idempotence zprávy zákazníkovi s odkazem na odeslanou verzi nabídky ({@see QuoteSentTemplate}, #1530): jedna zpráva
 * na odeslání. Tvar klíče zná jen tahle třída, stejně jako `IssuedMessageKey` u dokladu.
 */
final class QuoteSentKey
{
    public static function of(string $revisionId): string
    {
        return "quote:{$revisionId}:sent_message";
    }

    /** ID odeslané verze z klíče zprávy `$key`; `null`, když klíč není klíčem zprávy o odeslané nabídce. */
    public static function revisionOf(string $key): ?string
    {
        $parts = explode(':', $key);

        return count($parts) === 3 && Str::isUuid($parts[1]) && self::of($parts[1]) === $key ? $parts[1] : null;
    }

    /** Má zákazník zprávu s verzí `$revisionId`, nebo mu teprve odejde? Čte ve firmě volajícího. */
    public static function onItsWay(string $revisionId): bool
    {
        return RoomMessage::kept()->where('idempotency_key', self::of($revisionId))->exists();
    }
}
