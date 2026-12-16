<?php

namespace App\Domain\Documents\Messages\Reminder;

use Illuminate\Support\Str;

/**
 * Klíč zprávy s připomínkou platby faktury (#53): klíč odvozený z klíče volání s ID faktury na konci, jako u zpráv
 * k termínu (`AppointmentMessageKey`). Tvrzení šablony ID dokladu nést nesmí (jen čísla a časy, `OutboundBoundaryTest`),
 * proto ho nese klíč: podle něj přeověření před odesláním najde fakturu a složka pozná, ke kterému dokladu připomínka
 * odešla. Vlastní značka v klíči je druh připomínky, takže jiná zpráva o dokladu se za připomínku nepočítá (review #1774).
 * Totéž volání nad týmž dokladem dá týž klíč. Tvar klíče zná jen tahle třída.
 */
final class ReminderMessageKey
{
    /** Bez podtržítka: konec klíče se hledá přes `like` a `_` by tam znamenal libovolný znak. */
    private const string MARKER = ':payment-reminder:';

    /** Klíč zprávy pod klíčem `$key` k faktuře `$documentId`. */
    public static function of(string $key, string $documentId): string
    {
        return $key.self::suffix($documentId);
    }

    /** Konec klíče každé připomínky faktury `$documentId`. */
    public static function suffix(string $documentId): string
    {
        return self::MARKER.Str::lower($documentId);
    }

    /** Faktura, ke které připomínka podle klíče `$key` patří; `null`, když klíč není klíčem připomínky. */
    public static function documentId(string $key): ?string
    {
        $id = str_contains($key, self::MARKER) ? Str::afterLast($key, self::MARKER) : '';

        return Str::isUuid($id) ? $id : null;
    }
}
