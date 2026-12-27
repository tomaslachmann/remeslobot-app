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

    /**
     * Klíč potvrzení znovu kvůli `$causeId`: Bářině zprávě, která zákazníkovi termín neřekla (pojistka #793), nebo
     * uvolnění přesunu, po kterém původní termín platí dál (#2449). Jedno na příčinu, takže ho nezdvojí ani opakované
     * zpracování.
     */
    public static function after(string $appointmentId, string $causeId): string
    {
        return self::of($appointmentId).':'.$causeId;
    }

    /** Termín, ke kterému klíč patří (i klíč pojistky); `null`, když je klíč odjinud. */
    public static function appointmentId(string $key): ?string
    {
        if (! str_starts_with($key, self::PREFIX)) {
            return null;
        }
        $id = Str::before(substr($key, strlen(self::PREFIX)), ':');

        return Str::isUuid($id) ? $id : null;
    }
}
