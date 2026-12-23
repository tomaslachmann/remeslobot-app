<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Releases\UnconfirmedTwoSlotsTemplate;
use App\Domain\Appointments\Templates\AlternativeTimes;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Appointments\Templates\SlotsMember;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use Closure;
use Illuminate\Support\Str;

/**
 * Uvolněný termín z tvrzení `appointment` omluv ({@see ApologyTwoSlotsTemplate}, {@see ApologyNoSlotsTemplate}, #231
 * část 4): budoucí termín zákazníka subjektu tahu ({@see SubjectAppointment}), který nevyšel kvůli řemeslníkovi.
 * Omluva patří jen k podržení, které řemeslník nepotvrdil do lhůty (`expired`), a k podržení, které prohrálo srážku
 * (`lost_collision`, #231: „Prohraná srážka: termín uvolněn hned, šablona se 2 sloty“). Co ukončil zákazník sám
 * (odmítl, stáhl, nepotvrdil), omluvu nedostane, a uvolněná žádost o přesun taky ne: původní termín platí dál a omluva
 * by zákazníkovi řekla, že nevyšel (moje rozhodnutí, implementace). Omluvu k témuž termínu zákazník dostane nejvýš
 * jednou, ať s časy, nebo bez nich; pozná se podle klíče zprávy ({@see AppointmentMessageKey::released()}). Omluva,
 * kterou přeověření stáhlo, protože nabízený čas mezitím obsadili, nebo fronta neodeslanou po konci platnosti
 * ({@see Rechecks::withoutStale()}), se nepočítá: nová s jinými časy odejít smí (review #1349 S2). Stažený nový pokus
 * omluvy, o které se neví, jestli došla (`retries_unknown`), se počítá: první zákazník možná dostal.
 *
 * Termín, který zákazník do lhůty nepotvrdil a uvolnila ho Bára podle dohody nebo systém po prodloužené lhůtě, má místo
 * omluvy vlastní zprávu ({@see self::unconfirmed()}, {@see UnconfirmedTwoSlotsTemplate}; zakladatel 23. 12. 2026: „Ano, Bára
 * mu napíše a nabídne jiný čas (Doporučeno)“). Termín, který uvolnil řemeslník, zprávu nedostane. „Nejvýš jednou“ platí i pro ni.
 *
 * Registr přeověření se bere z kontejneru až při volání (review #1349 L3): nabídky žijí v katalogu nástrojů celý běh
 * workeru a přeověření `offered_slots_taken` drží kalendář se scoped svátky (`TurnToolsGraphTest`).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class ReleasedAppointment
{
    public const string NOT_RELEASED = 'Termín %s není budoucí termín tohoto zákazníka, který nevyšel kvůli řemeslníkovi (nepotvrzené podržení nebo prohraná srážka); nic neodešlo.';

    public const string NOT_UNCONFIRMED = 'Termín %s není budoucí termín tohoto zákazníka, který se uvolnil sám, protože ho zákazník do lhůty nepotvrdil; nic neodešlo.';

    public const string NEWER_TIME = 'Místo uvolněného termínu %s už zákazník má jiný čas; nic neodešlo.';

    public const string ALREADY = 'Zprávu k uvolněnému termínu %s už zákazník má; nic neodešlo.';

    /** Proč termín skončil, když se za něj zákazníkovi omlouvá. */
    private const array APOLOGIZED = [EndReason::Expired, EndReason::LostCollision];

    public function __construct(private SubjectAppointment $appointments) {}

    /**
     * Uvolněný termín `$id` zákazníka z ohniska `$focus`, za který se mu omluvit, nebo proč ne (text pro model).
     *
     * @param  Focus  $focus
     */
    public function find(string $id, array $focus): Appointment|string
    {
        return $this->released($id, $focus, self::NOT_RELEASED, fn (Appointment $appointment): bool => in_array($appointment->end_reason, self::APOLOGIZED, true));
    }

    /**
     * Uvolněný termín `$id` zákazníka z ohniska `$focus`, který zákazník do lhůty nepotvrdil a neuvolnil ho řemeslník, nebo
     * proč ne (text pro model). Kdo termín po lhůtě uvolnil, důvod konce neříká, ví to konzument, který uvolňuje podle dohody.
     *
     * @param  Focus  $focus
     */
    public function unconfirmed(string $id, array $focus): Appointment|string
    {
        return $this->released($id, $focus, self::NOT_UNCONFIRMED, fn (Appointment $appointment): bool => $appointment->end_reason === EndReason::Unconfirmed
            || app(UnconfirmedAppointments::class)->releasedByAgreement($appointment->id));
    }

    /**
     * Tvrzení zprávy se dvěma jinými časy místo termínu `$appointment` ({@see AlternativeSlots::instead()}); `null`, když
     * je kalendář nemá. Kalendář se bere z kontejneru až při volání, drží scoped svátky (`TurnToolsGraphTest`).
     *
     * @return list<TemplateClaim>|null
     */
    public function twoSlots(Appointment $appointment): ?array
    {
        $slots = app(AlternativeSlots::class)->instead($appointment);
        if (count($slots) < 2) {
            return null;
        }
        $timezone = Company::current()->timezone;

        return [AlternativeTimes::in($timezone, $slots[0], $slots[1]), AppointmentTime::in($timezone, $appointment->startsAt()), SlotsMember::of($appointment->worker_user_id)];
    }

    /**
     * Klíč zprávy s ID uvolněného termínu.
     *
     * @param  array<string, string>  $ids
     */
    public function key(array $ids, string $key): string
    {
        return AppointmentMessageKey::released($key, $ids['appointment'] ?? '');
    }

    /**
     * Budoucí uvolněný termín, který není žádostí o přesun, sedí na něj `$why` a zprávu o něm zákazník ještě nemá.
     *
     * @param  Focus  $focus
     * @param  Closure(Appointment): bool  $why
     */
    private function released(string $id, array $focus, string $refusal, Closure $why): Appointment|string
    {
        $appointment = $this->appointments->find($id, $focus);
        if ($appointment === null || $appointment->state !== AppointmentState::Released || $appointment->replaces_appointment_id !== null || ! $why($appointment)) {
            return sprintf($refusal, $id);
        }
        if ($appointment->hasNewerTime()) {
            return sprintf(self::NEWER_TIME, $id);
        }
        // Bez místnosti zákazníka nástroj nabídku nevolá (`NO_CUSTOMER` dřív).
        $room = $focus['room_id'];

        return $room !== null && $this->told($room, $appointment->id) ? sprintf(self::ALREADY, $id) : $appointment;
    }

    /** Je v místnosti `$roomId` (i spojené) zpráva k uvolněnému termínu `$appointmentId` v jakémkoli stavu, kromě stažené jako neplatné? */
    private function told(string $roomId, string $appointmentId): bool
    {
        $keys = app(Rechecks::class)->withoutStale(RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($roomId))->where('direction', MessageDirection::Outbound)
            ->whereIn('template', [ApologyTwoSlotsTemplate::NAME, ApologyNoSlotsTemplate::NAME, UnconfirmedTwoSlotsTemplate::NAME]))->pluck('idempotency_key');

        return $keys->contains(fn (?string $key): bool => Str::lower((string) AppointmentMessageKey::releasedOf((string) $key)) === Str::lower($appointmentId));
    }
}
