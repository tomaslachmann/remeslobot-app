<?php

namespace App\Domain\Assistant\Tools\RescheduleAppointment;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Assistant\Tools\CalledAppointment\CalledAppointment;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\AgreedParts;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\HoldForCustomer\HoldForCustomerCommand;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Termín z `appointment_id`, který řemeslník chce přesunout (#1601), a jeho nový čas: jediné místo, kde ho najde
 * nástroj {@see RescheduleAppointmentTool} (přesun kartou se zprávou) i {@see RecordAgreedRescheduleTool} (přesun domluvený
 * mimo aplikaci, #1913) a kde se po pravdě řekne, proč přesunout nejde. Přesunout jde domluvený termín a nabídku čekající
 * na zákazníka; stav rozřadí {@see CalledAppointment} s texty přesunu. Který termín a čas myslí, určí model (ADR 0041);
 * čas se převede stejně jako zápis domluveného ({@see AgreedParts}). Texty jsou pro model. TODO(#746): texty bez evalu.
 */
final class MovableAppointment
{
    public const string NOT_MOVED = 'Nic se nepřesunulo. ';

    public const string NOT_FOUND = self::NOT_MOVED.'Takový termín nenajdu. Najdi ho přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id.';

    public const string STARTED = self::NOT_MOVED.'Ten termín už začal nebo proběhl, přesunout ho nejde. Řekni mu to.';

    public const string AWAITS_HIM = self::NOT_MOVED.'Tenhle termín čeká na jeho odpověď (žádost zákazníka). Jiný čas zákazníkovi navrhni přes answer_appointment_card.';

    /** Termín už neplatí; `%s` je věta podle důvodu konce (sdílená se zrušením, {@see CancellableAppointment::ENDED_BECAUSE}). */
    public const string ENDED = self::NOT_MOVED.'%s Řekni mu po pravdě, jak to s ním je; tenhle termín přesunout nejde.';

    /** Přesunutý termín: věta zrušení by radila rušit, tady se přesouvá. */
    public const string SUPERSEDED = 'Ten termín se už přesunul na jiný čas a tenhle neplatí; platí přesunutý. Přečti si aktuální termín (get_day_schedule, get_week_schedule nebo get_record) a zeptej se ho, jestli má přesunout ten.';

    /** Přesun termínu od řemeslníka už čeká na zákazníka; `%s` je jeho appointment_id. */
    public const string PENDING = self::NOT_MOVED.'Přesun tohoto termínu už čeká, až ho zákazník potvrdí (appointment_id %s), a původní termín zatím platí. Řekni mu to; když chce jiný čas, přesuň ten čekající přesun.';

    /** Zákazník žádá o přesun termínu a žádost čeká na řemeslníka (review #1920 S1); `%s` je appointment_id žádosti. */
    public const string REQUESTED = self::NOT_MOVED.'Zákazník už žádá o přesun tohoto termínu (appointment_id %s) a žádost čeká na jeho odpověď; původní termín zatím platí. Jiný čas zákazníkovi navrhni přes answer_appointment_card.';

    /** Nový čas už začal nebo uplynul ({@see OfferedTimes::requireAhead()}). */
    public const string PASSED = self::NOT_MOVED.'Nový čas už začal nebo uplynul. Zeptej se ho, na kdy termín přesunout.';

    /** Termín z volání, který jde přesunout, nebo text pro model, proč ne; čte v kontextu firmy tahu. */
    public static function open(ToolCall $call, string $companyId): Appointment|string
    {
        $texts = new CalledAppointment(self::NOT_FOUND, self::AWAITS_HIM, self::STARTED, self::ENDED, [...CancellableAppointment::ENDED_BECAUSE, 'superseded' => self::SUPERSEDED]);

        return $texts->open($call, $companyId, self::pending(...));
    }

    /**
     * Části nového času termínu nabízeného zákazníkovi, volné pro jeho pracovníka (čas termínu samého a jeho původního se
     * nepočítá), nebo instruktivní chyba: chyba času z {@see AgreedParts}, čas, který už začal, nebo obsazený čas s větami
     * nabídky. Čte v kontextu firmy volajícího.
     *
     * @return non-empty-list<TimeRange>|string
     */
    public static function during(Appointment $appointment, mixed $parts, Timezone $timezone, string $companyId): array|string
    {
        $during = self::parts($appointment, $parts, $timezone);
        if (is_string($during)) {
            return $during;
        }
        try {
            OfferedTimes::requireAhead($during[0]->start);
        } catch (Rejection) {
            return self::PASSED;
        }

        return self::free($appointment, $during, $companyId, OfferAppointmentTool::TIME_TAKEN, OfferAppointmentTool::COLLIDES);
    }

    /**
     * Části nového času přesunu už domluveného se zákazníkem: jako {@see self::during()}, jen minulý čas projde (zpětný
     * zápis, zakladatel 11. 12. 2026: „Ano, zpětný zápis má jít (Doporučeno)“) a obsazený čas má věty zápisu domluveného
     * termínu ({@see RecordAgreedAppointmentTool}). Čte v kontextu firmy volajícího.
     *
     * @return non-empty-list<TimeRange>|string
     */
    public static function agreed(Appointment $appointment, mixed $parts, Timezone $timezone, string $companyId): array|string
    {
        $during = self::parts($appointment, $parts, $timezone);

        return is_string($during) ? $during : self::free($appointment, $during, $companyId, RecordAgreedAppointmentTool::TIME_TAKEN, RecordAgreedAppointmentTool::COLLIDES);
    }

    /**
     * Části nového času v druhu termínu a pro jeho pracovníka, nebo chyba času z {@see AgreedParts}.
     *
     * @return non-empty-list<TimeRange>|string
     */
    private static function parts(Appointment $appointment, mixed $parts, Timezone $timezone): array|string
    {
        return app(AgreedParts::class)->of($appointment->kind, $parts, $appointment->worker_user_id, $timezone);
    }

    /**
     * Čas volný pro pracovníka termínu, nebo věta obsazeného času ({@see RecordAgreedAppointmentTool::taken()}).
     *
     * @param  non-empty-list<TimeRange>  $during
     * @return non-empty-list<TimeRange>|string
     */
    private static function free(Appointment $appointment, array $during, string $companyId, string $timeTaken, string $collides): array|string
    {
        try {
            HoldForCustomerCommand::ensureFree($appointment->worker_user_id, $during, $appointment->ownTimeIds());
        } catch (Rejection $rejection) {
            // `ensureFree()` odmítá jen obsazený čas; jiný důvod řekne po pravdě.
            return RecordAgreedAppointmentTool::taken($rejection->reasonCode, $rejection->data, $companyId, $timeTaken, $collides)
                ?? self::NOT_MOVED.$rejection->getMessage();
        }

        return $during;
    }

    /** Čekající přesun termínu: od řemeslníka čeká na zákazníka, žádost zákazníka čeká na řemeslníka; jinak `null`. */
    private static function pending(Appointment $appointment): ?string
    {
        $pending = Appointment::pendingRescheduleOf($appointment->id)->first(['id', 'state']);

        if ($pending === null) {
            return null;
        }

        return sprintf($pending->state === AppointmentState::AwaitingTradesman ? self::REQUESTED : self::PENDING, $pending->id);
    }
}
