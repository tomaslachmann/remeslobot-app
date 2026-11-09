<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Questions\CollisionQuestions;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;

/**
 * Otázky řemeslníkovi k termínům (návrhy přes {@see ConsumerActions}, rozhodnutí zakladatele
 * 3 a 6 v #27), založené z logu, takže se po pádu neztratí:
 * - srážka: nové podržení čeká na řemeslníka a překrývá jiný čekající termín → otázka s návrhem
 *   řešení, že čas dostane dřívější termín: dřívější podržení řemeslník potvrdí a pozdější se pak
 *   uvolní ({@see LostCollisions}); u dřívější nabídky řemeslníka, která čeká na zákazníka, se pozdější
 *   podržení uvolní jako prohraná srážka hned a nabídka platí dál (review #348, kolo 4, S1). Obsah
 *   otázky určí {@see CollisionQuestions}, i když dřívější termín chybí (fail-closed);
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
        private CollisionQuestions $collisions,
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
        $appointment = $this->current($event);
        if (! is_string($keptId) || $appointment?->state !== AppointmentState::AwaitingTradesman) {
            return;
        }
        $this->raise($event, $appointment, 'collision', $this->collisions->payload($appointment, Appointment::query()->find($keptId)));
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
