<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AgreedOutsideApp;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Confirmations\ConfirmationInRoom;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Confirmations\ToldCustomer;
use App\Domain\Appointments\Consumers\CustomerConfirmations;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;

/**
 * Potvrzení domluveného termínu z myšlení ({@see AppointmentConfirmedTemplate}, oblast termínů, #227): zákazník se
 * dozví, že termín platí. Tvrzení termínu musí být domluvený termín zákazníka subjektu tahu, který ještě nezačal
 * ({@see Appointment::standsAgreed()}) a nedomluvený mimo aplikaci ({@see AgreedOutsideApp}, zákazník ho zná, #1598), a potvrzení k němu nesmí v místnosti být v žádném stavu
 * ({@see ConfirmationInRoom}, totéž čte kód po souhlasu řemeslníka, {@see CustomerConfirmations}, #1615): potvrzení
 * po souhlasu řemeslníka a pojistku po Bářině zprávě posílá kód ({@see ConfirmationKey}), zprávu, kterou řemeslník
 * vrátil, myšlení znovu neposílá a zákazník termín nedostane dvakrát. Neposílá ho ani zákazníkovi, kterému Bára domluvený
 * termín už řekla v rozhovoru ({@see self::told()}). Klíč zprávy nese ID termínu
 * ({@see AppointmentMessageKey}), takže přeověření před odesláním zprávu zastaví, když termín mezitím přestal platit.
 */
final readonly class AppointmentConfirmedOffer implements TemplateOffer
{
    public const string NOT_AGREED = 'Termín %s není domluvený termín tohoto zákazníka, který ještě nezačal; nic neodešlo.';

    public const string ALREADY = 'Potvrzení termínu %s už zákazník má nebo ho dostane; nic neodešlo.';

    public const string OUTSIDE_APP = 'Termín %s domluvil řemeslník se zákazníkem mimo aplikaci, zákazník ho zná; nic neodešlo.';

    public function __construct(private SubjectAppointment $appointments, private AgreedOutsideApp $outsideApp, private EventLog $events) {}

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
        if ($room !== null && (ConfirmationInRoom::exists($room, $appointment->id) || $this->told($room, $appointment->id))) {
            return sprintf(self::ALREADY, $id);
        }

        return [AppointmentTime::in(Company::current()->timezone, $appointment->startsAt())];
    }

    public function messageKey(array $ids, string $key): string
    {
        return AppointmentMessageKey::of($key, $ids['appointment'] ?? '');
    }

    /**
     * Řekla už zákazníkovi domluvený termín jiná zpráva v místnosti `$roomId` (i spojené), která mu zůstala
     * ({@see ToldCustomer}, review #2418 S2)? Počítá se až od poslední domluvy: dřívější „podržím a ověřím“ nese týž
     * termín, ale že platí, zákazník z něj neví.
     */
    private function told(string $roomId, string $appointmentId): bool
    {
        $agreed = $this->events->latest(AppointmentAgreed::class, $appointmentId);

        return $agreed !== null && ToldCustomer::in(
            RoomMessage::kept()->whereIn('room_id', RoomRedirect::merged($roomId))->where('created_at', '>=', $agreed->occurredAt->toIso8601ZuluString('microsecond')),
            $appointmentId,
        );
    }
}
