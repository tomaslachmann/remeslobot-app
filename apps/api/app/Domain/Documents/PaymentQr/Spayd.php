<?php

namespace App\Domain\Documents\PaymentQr;

/**
 * Řetězec QR platby ve formátu SPD 1.0 (specifikace ČBA, qr-platba.cz) z hotových údajů. Z vystaveného dokladu
 * ho skládá {@see DocumentQr}, jediné místo pro PDF dokladu (#272), zprávu s fakturou (#277) i připomínku platby, která
 * ho nese na zbytek (#1523).
 *
 * Pole jdou v pevném pořadí podle klíče (`ACC`, `AM`, `CC`, `DT`, `MSG`, `X-VS`), stejné údaje tedy dají vždy
 * stejný řetězec. Je to i pořadí kanonického tvaru pro `CRC32`, které se zatím nepřidává (je volitelné).
 * Zpráva přichází bez diakritiky ({@see QrPayment}), takže řetězec je celý v ASCII.
 *
 * TODO(#272): QR z PDF ručně načíst ve 3 bankovních aplikacích: částka, VS, splatnost, zpráva o 60 znacích
 * s odstraněnou diakritikou, `%` (`%25`) a `*` (`%2A`).
 */
final class Spayd
{
    public const string HEADER = 'SPD*1.0';

    /** Stejné údaje dávají vždy stejný řetězec. */
    public static function encode(QrPayment $payment): string
    {
        $fields = [
            'ACC' => $payment->account->value,
            'AM' => sprintf('%d.%02d', intdiv($payment->amount, 100), $payment->amount % 100),
            'CC' => $payment->currency,
            'DT' => $payment->dueDate === null ? null : sprintf('%04d%02d%02d', $payment->dueDate->year, $payment->dueDate->month, $payment->dueDate->day),
            'MSG' => $payment->message === null ? null : self::escape($payment->message),
            'X-VS' => $payment->variableSymbol,
        ];
        $parts = [self::HEADER];
        foreach (array_filter($fields, fn (?string $value) => $value !== null) as $key => $value) {
            $parts[] = $key.':'.$value;
        }

        // Bez hvězdičky na konci, jako v příkladu specifikace; poslední hodnotu ukončí konec řetězce.
        return implode('*', $parts);
    }

    /**
     * Hvězdička odděluje pole, proto se v hodnotě zapíše jako `%2A`. Hodnota smí nést URL kódování, a tak se
     * i samotné `%` zapíše jako `%25`, aby ho čtečka nevzala za začátek kódu.
     */
    public static function escape(string $value): string
    {
        return str_replace(['%', '*'], ['%25', '%2A'], $value);
    }
}
