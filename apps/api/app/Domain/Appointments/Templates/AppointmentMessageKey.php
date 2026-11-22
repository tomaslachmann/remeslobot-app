<?php

namespace App\Domain\Appointments\Templates;

use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Side;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Klíč idempotence zprávy k termínu, kterou zákazníkovi zahajuje myšlení (#227, review #1261 B1): klíč odvozený
 * z klíče volání s ID termínu na konci. Zpráva může čekat ve frontě (tiché hodiny, okno na vrácení) a přeověření
 * před odesláním podle klíče najde termín zprávy (`StillAgreedRecheck`), stejně jako u potvrzení termínu
 * (`ConfirmationKey`). Idempotence zůstává: totéž volání se stejným termínem dá vždy týž klíč.
 *
 * Zpráva k termínu, který na někoho čeká (připomínka potvrzení, „pořád ověřuju“, #231), nese v klíči i stranu, na kterou
 * čeká, a verzi termínu ({@see self::awaiting()}): před odesláním ji přeověří `StillAwaitingRecheck`, ne přeověření
 * domluveného termínu. Verze hlídá, že zpráva mluví o tomtéž čase a lhůtě (nový čas zůstává v řádku termínu, review #1330 S1).
 *
 * Omluva po uvolněném termínu (#231 část 4) nese termín ve vlastním tvaru ({@see self::released()}): termín už skončil,
 * přeověření domluveného ani čekajícího termínu ji nezastaví, a podle klíče se pozná, že omluva k termínu už je.
 * Omluva s nabídnutými časy je nese v klíči taky: před odesláním je přeověří `SlotsStillFreeRecheck` (review #1349 S2).
 */
final class AppointmentMessageKey
{
    private const string MARKER = ':appointment:';

    private const string AWAITING = ':awaiting-%s-v';

    private const string RELEASED = ':released:';

    private const string SLOTS = ':slots:';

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

    /** Klíč zprávy pod klíčem `$key` k termínu `$appointmentId` ve verzi `$version`, který čeká na stranu `$side`. */
    public static function awaiting(string $key, string $appointmentId, Side $side, int $version): string
    {
        return $key.sprintf(self::AWAITING, $side->value).$version.':'.Str::lower($appointmentId);
    }

    /**
     * Termín, strana, na kterou čekal, a jeho verze, když zpráva vznikla ({@see self::awaiting()}); `null`, když je klíč
     * odjinud.
     *
     * @return array{string, Side, int}|null
     */
    public static function awaitingOf(string $key): ?array
    {
        foreach (Side::cases() as $side) {
            $marker = sprintf(self::AWAITING, $side->value);
            [$version, $id] = str_contains($key, $marker) ? explode(':', Str::afterLast($key, $marker), 2) + ['', ''] : ['', ''];
            if (ctype_digit($version) && Str::isUuid($id)) {
                return [$id, $side, (int) $version];
            }
        }

        return null;
    }

    /**
     * Klíč omluvy pod klíčem `$key` k uvolněnému termínu `$appointmentId`, s časy `$slots`, které nabízí (začátek a
     * konec v sekundách od epochy).
     *
     * @param  list<TimeRange>  $slots
     */
    public static function released(string $key, string $appointmentId, array $slots = []): string
    {
        $times = implode(',', array_map(fn (TimeRange $slot): string => $slot->start->getTimestamp().'-'.$slot->end->getTimestamp(), $slots));

        return $key.self::RELEASED.Str::lower($appointmentId).($slots === [] ? '' : self::SLOTS.$times);
    }

    /** Uvolněný termín omluvy podle klíče ({@see self::released()}); `null`, když je klíč odjinud. */
    public static function releasedOf(string $key): ?string
    {
        $id = str_contains($key, self::RELEASED) ? Str::before(Str::afterLast($key, self::RELEASED), ':') : '';

        return Str::isUuid($id) ? $id : null;
    }

    /**
     * Časy, které omluva nabízí, podle klíče ({@see self::released()}); prázdné, když je klíč nenese.
     *
     * @return list<TimeRange>
     */
    public static function releasedSlotsOf(string $key): array
    {
        if (self::releasedOf($key) === null || ! str_contains($key, self::SLOTS)) {
            return [];
        }
        $slots = [];
        foreach (explode(',', Str::afterLast($key, self::SLOTS)) as $pair) {
            [$start, $end] = explode('-', $pair, 2) + ['', ''];
            if (! ctype_digit($start) || ! ctype_digit($end)) {
                return [];
            }
            $slots[] = new TimeRange(CarbonImmutable::createFromTimestamp((int) $start), CarbonImmutable::createFromTimestamp((int) $end));
        }

        return $slots;
    }
}
