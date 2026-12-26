<?php

namespace App\Domain\Appointments\Confirmations;

use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Events\EventLog;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Json\JsonObjects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Jediná definice „zákazníkovi termín řekla odchozí zpráva“ (review #1792, 3. čtení L1): {@see UnheardConfirmations}
 * (po potvrzení už termín slyšel) i {@see UnknownToCustomer} (omyl nejde zrušit bez zprávy). Pozná se ze struktury
 * zprávy, ne z jejího textu:
 *
 * - Bářina odpověď (i `write_customer`) nese termín tvrzením `appointment` ve sloupci `claims`; UUID v tvrzeních
 *   ukládají odchozí zprávy malými písmeny ({@see JsonObjects::canonicalUuids()});
 * - šablona k termínu (potvrzení, připomínka den předem, „pořád čeká“, omluva) nese ID termínu v klíči
 *   ({@see AppointmentMessageKey}, {@see ConfirmationKey}).
 *
 * Zprávu, kterou řemeslník napsal sám („Píšu sám“), pozná jen podle tvrzení, která nemá (vědomý okraj z review #1238).
 */
final class ToldCustomer
{
    /**
     * Řekla zákazníkovi termín `$appointmentId` některá ze zpráv `$messages`? Které zprávy se počítají (stav, místnost,
     * od kdy), určuje volající.
     *
     * @param  Builder<RoomMessage>  $messages
     */
    public static function in(Builder $messages, string $appointmentId): bool
    {
        $id = Str::lower($appointmentId);
        if ((clone $messages)->whereJsonContains('claims', [['kind' => AppointmentClaim::NAME, 'appointment_id' => $id]])->exists()) {
            return true;
        }

        return (clone $messages)->where('idempotency_key', 'ilike', '%'.$id.'%')->pluck('idempotency_key')
            ->contains(fn (mixed $key): bool => is_string($key) && in_array($id, self::appointmentsOf($key), true));
    }

    /**
     * Řekla už zákazníkovi domluvený termín `$appointmentId` jiná zpráva v místnosti `$roomId` (i spojené), která mu
     * zůstala ({@see RoomMessage::kept()}, review #2418 S2)? Počítá se až od poslední domluvy: dřívější „podržím a ověřím“
     * nese týž termín, ale že platí, zákazník z něj neví. Čte ve firmě z kontextu volajícího.
     */
    public static function sinceAgreed(EventLog $events, string $roomId, string $appointmentId): bool
    {
        $agreed = $events->latest(AppointmentAgreed::class, $appointmentId);

        return $agreed !== null && self::in(
            RoomMessage::kept()->whereIn('room_id', RoomRedirect::merged($roomId))->where('created_at', '>=', $agreed->occurredAt->toIso8601ZuluString('microsecond')),
            $appointmentId,
        );
    }

    /**
     * Termíny, které klíč zprávy nese, malými písmeny.
     *
     * @return list<string>
     */
    private static function appointmentsOf(string $key): array
    {
        $found = [AppointmentMessageKey::appointmentOf($key), AppointmentMessageKey::awaitingOf($key)[0] ?? null, AppointmentMessageKey::releasedOf($key)];

        return array_values(array_map(fn (string $id): string => Str::lower($id), array_filter($found, is_string(...))));
    }
}
