<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AgreedOutsideApp;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Consumers\CustomerConfirmations;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Company\Company;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use Illuminate\Support\Str;

/**
 * Potvrzení domluveného termínu z myšlení ({@see AppointmentConfirmedTemplate}, oblast termínů, #227): zákazník se
 * dozví, že termín platí. Tvrzení termínu musí být domluvený termín zákazníka subjektu tahu, který ještě nezačal
 * ({@see Appointment::standsAgreed()}) a nedomluvený mimo aplikaci ({@see AgreedOutsideApp}, zákazník ho zná, #1598), a potvrzení k němu nesmí v místnosti být v žádném stavu: potvrzení po
 * souhlasu řemeslníka a pojistku po Bářině zprávě posílá kód ({@see CustomerConfirmations}, {@see ConfirmationKey}),
 * zprávu, kterou řemeslník vrátil, myšlení znovu neposílá a zákazník termín nedostane dvakrát. Klíč zprávy nese ID
 * termínu ({@see AppointmentMessageKey}), takže přeověření před odesláním zprávu zastaví, když termín mezitím přestal
 * platit.
 *
 * TODO(#58): `ALREADY` hlídá jen směr „myšlení po kódu“. Konzument {@see CustomerConfirmations} nevidí potvrzení,
 * které právě poslalo myšlení v povolené oblasti, ani termín, který Bára řekla v odpovědi tvrzením; po povolení oblastí
 * by zákazník mohl dostat potvrzení dvakrát. Nabídka i konzument mají číst jedno sdílené „potvrzení termínu v místnosti“
 * (review #1286 L5).
 */
final readonly class AppointmentConfirmedOffer implements TemplateOffer
{
    public const string NOT_AGREED = 'Termín %s není domluvený termín tohoto zákazníka, který ještě nezačal; nic neodešlo.';

    public const string ALREADY = 'Potvrzení termínu %s už zákazník má nebo ho dostane; nic neodešlo.';

    public const string OUTSIDE_APP = 'Termín %s domluvil řemeslník se zákazníkem mimo aplikaci, zákazník ho zná; nic neodešlo.';

    public function __construct(private SubjectAppointment $appointments, private AgreedOutsideApp $outsideApp) {}

    public function name(): string
    {
        return AppointmentConfirmedTemplate::NAME;
    }

    public function description(): string
    {
        return 'potvrzení domluveného termínu, zákazník se dozví, že termín platí a s ním počítáme; jen když mu potvrzení k termínu ještě nepřišlo (tvrzení appointment: domluvený termín zákazníka)';
    }

    public function claimKinds(): array
    {
        return ['appointment'];
    }

    public function claims(array $ids, array $focus): array|string
    {
        $id = $ids['appointment'] ?? '';
        $appointment = $this->appointments->find($id, $focus);
        if ($appointment === null || ! $appointment->standsAgreed()) {
            return sprintf(self::NOT_AGREED, $id);
        }
        if ($this->outsideApp->of($appointment->id)) {
            return sprintf(self::OUTSIDE_APP, $id);
        }
        // Bez místnosti zákazníka nástroj nabídku nevolá (`NO_CUSTOMER` dřív), takže tu není co hledat (review #1286 L3).
        $room = $focus['room_id'];
        if ($room !== null && $this->confirmed($room, $appointment->id)) {
            return sprintf(self::ALREADY, $id);
        }

        return [AppointmentTime::in(Company::current()->timezone, $appointment->startsAt())];
    }

    public function messageKey(array $ids, string $key): string
    {
        return AppointmentMessageKey::of($key, $ids['appointment'] ?? '');
    }

    /** Je v místnosti `$roomId` (i spojené) potvrzení termínu `$appointmentId` v jakémkoli stavu? Podle klíče zprávy. */
    private function confirmed(string $roomId, string $appointmentId): bool
    {
        $keys = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($roomId))->where('direction', MessageDirection::Outbound)
            ->where('template', AppointmentConfirmedTemplate::NAME)->pluck('idempotency_key');

        return $keys->contains(fn (?string $key): bool => Str::lower((string) AppointmentMessageKey::appointmentOf((string) $key)) === Str::lower($appointmentId));
    }
}
