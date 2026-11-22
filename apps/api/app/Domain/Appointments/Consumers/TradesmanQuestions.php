<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;

/**
 * Otázky řemeslníkovi k termínům (návrhy přes {@see ConsumerActions}, rozhodnutí zakladatele
 * 6 v #27), založené z logu, takže se po pádu neztratí: zákazník nepotvrdil do lhůty → otázka
 * „Uvolnit, nebo ještě počkat?“, termín zůstává držený.
 *
 * Srážku dvou zákazníků kód otázkou neřeší: událost srážky probudí myšlení hned a to řemeslníkovi
 * navrhne řešení (`propose_collision_resolution`, #352, rozhodnutí orchestrátora 22. 11. 2026, D1 a D3).
 *
 * Stav čte konzument z tabulek: termín, který mezitím přestal čekat nebo se změnil (jiná verze),
 * otázku nedostane. Otázka nese verze termínů a odpověď je předá akci (review #185, N1). Klíč návrhu
 * je odvozený z ID události, takže opakované zpracování druhou otázku nezaloží.
 */
final readonly class TradesmanQuestions implements Consumer
{
    public function __construct(
        private ConsumerActions $actions,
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
        if ($event->is(AppointmentUnconfirmed::class)) {
            $this->unconfirmed($event);
        }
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
