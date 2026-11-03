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
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Support\Time\TimeRange;
use RuntimeException;

/**
 * Otázky řemeslníkovi k termínům (návrhy přes {@see Proposals::raise()}, rozhodnutí zakladatele
 * 3 a 6 v #27), založené z logu, takže se po pádu neztratí:
 * - srážka: nové podržení čeká na řemeslníka a překrývá jiné čekající → otázka s návrhem řešení
 *   (dřívější podržení čas dostane, pozdějšímu parťák nabídne 2 jiné volné časy);
 * - zákazník nepotvrdil do lhůty → otázka „Uvolnit, nebo ještě počkat?“, termín zůstává držený.
 *
 * Stav čte konzument z tabulek: termín, který mezitím přestal čekat, otázku nedostane. Klíč návrhu
 * je odvozený z ID události, takže opakované zpracování druhou otázku nezaloží.
 */
final readonly class TradesmanQuestions implements Consumer
{
    public function __construct(
        private Proposals $proposals,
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
        $kept = $event->payload['collides_with_appointment_id'] ?? null;
        $appointment = Appointment::query()->find($event->aggregateId);
        if (! is_string($kept) || $appointment?->state !== AppointmentState::AwaitingTradesman) {
            return;
        }
        $this->raise($event, $appointment, 'collision', [
            'kind' => 'appointment_collision',
            'appointment_id' => $appointment->id,
            'kept_appointment_id' => $kept,
            'alternatives' => array_map(fn (TimeRange $slot) => [
                'starts_at' => $slot->start->toIso8601String(),
                'ends_at' => $slot->end->toIso8601String(),
            ], $this->alternatives->for($appointment)),
        ]);
    }

    private function unconfirmed(StoredEvent $event): void
    {
        $appointment = Appointment::query()->find($event->aggregateId);
        if ($appointment?->state !== AppointmentState::AwaitingCustomer) {
            return;
        }
        $this->raise($event, $appointment, 'unconfirmed', ['kind' => 'appointment_unconfirmed', 'appointment_id' => $appointment->id]);
    }

    /** @param array<string, mixed> $payload */
    private function raise(StoredEvent $event, Appointment $appointment, string $topic, array $payload): void
    {
        $result = $this->proposals->raise(Actor::assistant($event->companyId), new RaiseProposal(
            'question', AppointmentSubject::NAME, $appointment->id, $payload, "appointment:{$appointment->id}:{$topic}:{$event->id}",
        ));
        if (! $result->ok()) {
            throw new RuntimeException("Otázku k termínu nejde založit: {$result->reason}");
        }
    }
}
