<?php

namespace App\Domain\Appointments\Confirmations;

use Illuminate\Support\Str;

/**
 * Klíč idempotence potvrzení termínu zákazníkovi (#673): jedno na termín, ne na událost, takže ho
 * nezdvojí ani opakované zpracování. Podle klíče přeověření před odesláním najde termín zprávy.
 */
final class ConfirmationKey
{
    private const string PREFIX = 'appointment-confirmed:';

    public static function of(string $appointmentId): string
    {
        return self::PREFIX.$appointmentId;
    }

    /** Vzor `LIKE` pro klíče všech potvrzení termínů (#793). */
    public static function pattern(): string
    {
        return self::PREFIX.'%';
    }

    /** Termín, ke kterému klíč patří; `null`, když je klíč odjinud. */
    public static function appointmentId(string $key): ?string
    {
        if (! str_starts_with($key, self::PREFIX)) {
            return null;
        }
        $id = substr($key, strlen(self::PREFIX));

        return Str::isUuid($id) ? $id : null;
    }
}
