<?php

namespace App\Domain\Appointments\Templates;

use App\Domain\Appointments\Confirmations\ConfirmationKey;
use Illuminate\Support\Str;

/**
 * Klíč idempotence zprávy k termínu, kterou zákazníkovi zahajuje myšlení (#227, review #1261 B1): klíč odvozený
 * z klíče volání s ID termínu na konci. Zpráva může čekat ve frontě (tiché hodiny, okno na vrácení) a přeověření
 * před odesláním podle klíče najde termín zprávy (`StillAgreedRecheck`), stejně jako u potvrzení termínu
 * (`ConfirmationKey`). Idempotence zůstává: totéž volání se stejným termínem dá vždy týž klíč.
 */
final class AppointmentMessageKey
{
    private const string MARKER = ':appointment:';

    /** Klíč zprávy pod klíčem `$key` k termínu `$appointmentId`. */
    public static function of(string $key, string $appointmentId): string
    {
        return $key.self::MARKER.Str::lower($appointmentId);
    }

    /** Termín, ke kterému klíč patří; `null`, když je klíč odjinud. */
    public static function appointmentId(string $key): ?string
    {
        if (! str_contains($key, self::MARKER)) {
            return null;
        }
        $id = Str::afterLast($key, self::MARKER);

        return Str::isUuid($id) ? $id : null;
    }

    /**
     * Termín zprávy podle jejího klíče v obou tvarech, které termín nesou: potvrzení termínu od kódu ({@see ConfirmationKey})
     * i zpráva z myšlení ({@see self::of()}); `null`, když klíč termín nenese (review #1286 L2).
     */
    public static function appointmentOf(string $key): ?string
    {
        return ConfirmationKey::appointmentId($key) ?? self::appointmentId($key);
    }
}
