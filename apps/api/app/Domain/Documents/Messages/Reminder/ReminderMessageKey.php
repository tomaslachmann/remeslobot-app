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
    private const string MARKER = ':payment-reminder:';

    /**
     * Výraz SQL s ID faktury z klíče zprávy (prázdný u klíče bez značky). Nad ním je index `room_messages_payment_reminder_idx`
     * (migrace `add_payment_reminder_index_to_room_messages`) pro zprávy se šablonou; výraz se nesmí měnit bez indexu.
     */
    public const string DOCUMENT_SQL = "split_part(idempotency_key, '".self::MARKER."', 2)";

    /** Klíč zprávy pod klíčem `$key` k faktuře `$documentId`. */
    public static function of(string $key, string $documentId): string
    {
        return $key.self::MARKER.self::keyed($documentId);
    }

    /** ID faktury `$documentId`, jak ho nese klíč (malými písmeny), pro hledání přes {@see self::DOCUMENT_SQL}. */
    public static function keyed(string $documentId): string
    {
        return Str::lower($documentId);
    }

    /** Faktura, ke které připomínka podle klíče `$key` patří; `null`, když klíč není klíčem připomínky. */
    public static function documentId(string $key): ?string
    {
        // Úsek za první značkou, přesně jako `split_part(..., 2)` v {@see self::DOCUMENT_SQL}: jedno čtení klíče.
        $id = explode(self::MARKER, $key)[1] ?? '';

        return Str::isUuid($id) ? $id : null;
    }
}
