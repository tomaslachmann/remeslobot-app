<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Support\Time\TimeRange;

/**
 * Otázky řemeslníkovi k termínům (návrhy přes {@see ConsumerActions}, rozhodnutí zakladatele
 * 3 a 6 v #27), založené z logu, takže se po pádu neztratí:
 * - srážka: nové podržení čeká na řemeslníka a překrývá jiný čekající termín → otázka s návrhem
 *   řešení, že čas dostane dřívější termín: dřívější podržení řemeslník potvrdí a pozdější se pak
 *   uvolní ({@see LostCollisions}); u dřívější nabídky řemeslníka, která čeká na zákazníka, se pozdější
 *   podržení uvolní jako prohraná srážka hned a nabídka platí dál (review #348, kolo 4, S1);
 * - zákazník nepotvrdil do lhůty → otázka „Uvolnit, nebo ještě počkat?“, termín zůstává držený.
 *
 * Stav čte konzument z tabulek: termín, který mezitím přestal čekat nebo se změnil (jiná verze),
 * otázku nedostane. Otázka nese verze termínů a odpověď je předá akci (review #185, N1). Klíč návrhu
 * je odvozený z ID události, takže opakované zpracování druhou otázku nezaloží.
 */
final readonly class TradesmanQuestions implements Consumer
{
    public function __construct(
        private ConsumerActions $actions,
        private AlternativeSlots $alternatives,
    ) {}

    public function name(): string
    {
        return 'appointments.tradesman_questions';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        match (true) {
            $event->is(AppointmentRequested::class) => $this->collision($event),
            $event->is(AppointmentUnconfirmed::class) => $this->unconfirmed($event),
            default => null,
        };
    }

    private function collision(StoredEvent $event): void
    {
        $keptId = $event->payload['collides_with_appointment_id'] ?? null;
        $kept = is_string($keptId) ? Appointment::query()->find($keptId) : null;
        $appointment = $this->current($event);
        if ($kept === null || $appointment?->state !== AppointmentState::AwaitingTradesman) {
            return;
        }
        // Nabídku za zákazníka řemeslník potvrdit nemůže: návrh řešení ji nechá a podržení prohraje srážku.
        // TODO(#352): místo otázky návrh řešení parťáka, se kterým řemeslník souhlasí, nebo ho změní.
        $this->raise($event, $appointment, 'collision', [
            'kind' => $kept->state === AppointmentState::AwaitingCustomer ? 'appointment_offer_collision' : 'appointment_collision',
            'appointment_id' => $appointment->id,
            'version' => $appointment->version,
            'kept_appointment_id' => $kept->id,
            'kept_version' => $kept->version,
            'alternatives' => array_map(fn (TimeRange $slot) => [
                'starts_at' => $slot->start->toIso8601String(),
                'ends_at' => $slot->end->toIso8601String(),
            ], $this->alternatives->for($appointment)),
        ]);
    }

    private function unconfirmed(StoredEvent $event): void
    {
        $appointment = $this->current($event);
        if ($appointment?->state !== AppointmentState::AwaitingCustomer) {
            return;
        }
        $this->raise($event, $appointment, 'unconfirmed', ['kind' => 'appointment_unconfirmed', 'appointment_id' => $appointment->id, 'version' => $appointment->version]);
    }

    /** Termín ve verzi z události; termín, který se mezitím změnil, otázku nedostane. */
    private function current(StoredEvent $event): ?Appointment
    {
        $appointment = Appointment::query()->find($event->aggregateId);

        return $appointment?->version === ($event->payload['version'] ?? null) ? $appointment : null;
    }

    /** @param array<string, mixed> $payload */
    private function raise(StoredEvent $event, Appointment $appointment, string $topic, array $payload): void
    {
        $key = "appointment:{$appointment->id}:{$topic}:{$event->id}";
        $this->actions->run(Actor::assistant($event->companyId), new RaiseProposal('question', AppointmentSubject::NAME, $appointment->id, $payload, $key), $key);
    }
}
