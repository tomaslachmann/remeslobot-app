<?php

namespace App\Domain\Proposals\Commands\EndedTimeMessage;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CancelForTradesman\CancelForTradesmanCommand;
use App\Domain\Proposals\Commands\TradesmanMessage\TradesmanMessageStep;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zpráva zákazníkovi o zrušeném termínu (#1602): druhý krok řetězu karty `cancel_appointment`, po zrušení
 * ({@see CancelForTradesmanCommand}). Odešle ji společný základ kroku zprávy řemeslníka ({@see TradesmanMessageStep}).
 *
 * Text s časem termínu složil kód při vzniku karty a řemeslník ho schválil; čas skončeného termínu se už nemění. Že
 * termín zrušil právě řemeslník, zaručuje řetěz: krok běží jen po úspěšném zrušení v kroku před ním, a když termín
 * mezitím skončil jinak (zrušil ho zákazník), zrušení selže a řetěz skončí dřív. Kontrola tady je jen pojistka, že
 * termín opravdu neplatí (zrušený nebo uvolněný); stranu zrušení nečte.
 */
final readonly class EndedTimeMessageCommand extends TradesmanMessageStep
{
    public const string NAME = 'ended_time_message';

    /** Termín pořád platí: zpráva o zrušení neodejde (pojistka kroku, když řetěz zrušení přeskočí). */
    public const string STILL_STANDS = 'Termín pořád platí, zpráva o zrušení by neříkala pravdu.';

    /** Termín je jiného zákazníka než místnost, do které má zpráva jít. */
    public const string FOREIGN = 'Termín nepatří zákazníkovi místnosti.';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Vstup kroku: jediné místo, kde se skládá.
     *
     * @return array{appointment_id: string, text: string}
     */
    public static function input(string $appointmentId, string $text): array
    {
        return ['appointment_id' => $appointmentId, 'text' => $text];
    }

    protected function fields(): array
    {
        return ['appointment_id'];
    }

    /** @throws Rejection */
    protected function validateFields(array $input, SubjectRef $subject): void
    {
        $appointmentId = (string) PayloadFields::id($input, 'appointment_id', self::CODE);
        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Zpráva o zrušeném termínu patří do místnosti zákazníka.');
        }
        if (! self::belongs($appointmentId, $subject->id)) {
            throw new Rejection(self::CODE, self::FOREIGN);
        }
    }

    /** Patří termín `$appointmentId` zákazníkovi místnosti `$roomId`? Termín, který firma nemá, ne; čte ve firmě z kontextu. */
    public static function belongs(string $appointmentId, string $roomId): bool
    {
        try {
            return AppointmentCustomer::ofAppointment($appointmentId) === RoomCustomer::of($roomId);
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    protected function jobId(array $input): string
    {
        return self::appointment($input)->job_id;
    }

    /** Začátek zrušeného termínu. */
    public function mustKnowBy(array $input): array
    {
        return [self::appointment($input)->startsAt()];
    }

    /** @param  array<string, mixed>  $input */
    private static function appointment(array $input): Appointment
    {
        /** @var array{appointment_id: string} $input ověřený vstup */
        return AggregateLookup::find(Appointment::class, $input['appointment_id']);
    }

    protected function refusal(ApprovedCommand $command): ?string
    {
        return self::stands($command->input['appointment_id'] ?? null);
    }

    /** Proč zpráva o zrušení termínu `$appointmentId` neodejde, protože pořád platí, nebo `null`; čte ve firmě z kontextu. */
    public static function stands(mixed $appointmentId): ?string
    {
        $appointment = AggregateLookup::find(Appointment::class, is_string($appointmentId) ? $appointmentId : '');

        return in_array($appointment->state, [AppointmentState::Cancelled, AppointmentState::Released], true)
            ? null : self::STILL_STANDS;
    }
}
