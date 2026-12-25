<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\WakesAtOnce;

/**
 * Termín čeká na stranu (`state`) s novým časem: nový termín (`initial`, podržení nebo nabídka),
 * návrh jiného času, nebo přesun domluveného termínu (`replaces_appointment_id`). `collides_with_appointment_id`
 * je jiný čekající termín pracovníka, který se s tímto časem překrývá a o kterém rozhodne
 * řemeslník podle návrhu řešení z myšlení (srážka, rozhodnutí 3; které termíny to jsou, říká {@see CollisionGuard::collision()}).
 * Podnět ze srážky budí myšlení hned, i po kroku tahu zákazníka: řešení navrhne myšlení (#352, D1 a D3).
 */
final class AppointmentRequested implements ChangeNotice, ChangesLinkedRecord, LinksAggregates, WakesAtOnce
{
    use BelongsToAppointment;

    public function name(): string
    {
        return 'appointment.requested';
    }

    public function version(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return [
            'job_id' => Field::id(),
            'worker_user_id' => Field::id(),
            'kind' => Field::oneOf(...AppointmentKind::cases()),
            'state' => Field::oneOf(AppointmentState::AwaitingTradesman, AppointmentState::AwaitingCustomer),
            'initial' => Field::boolean(),
            // Verze termínu po novém čase: otázky ke staršímu času jsou zastaralé (review #185, N1).
            'version' => Field::integer(),
            'replaces_appointment_id' => Field::id()->nullable(),
            'collides_with_appointment_id' => Field::id()->nullable(),
        ];
    }

    public function wakesAtOnce(StoredEvent $event): bool
    {
        return is_string($event->payload['collides_with_appointment_id'] ?? null);
    }

    public function noticeText(array $payload, ?NoticedAppointment $appointment): string
    {
        return match (true) {
            $payload['replaces_appointment_id'] !== null => 'Zákazník chce domluvený termín přesunout. Původní termín platí, dokud přesun nepotvrdíš.',
            $payload['initial'] === true => 'Zákazník si vybral termín, čeká na tvoje potvrzení.',
            default => 'Zákazník navrhuje jiný čas termínu.',
        };
    }

    /** Čtení zakázky nese větu stavu podle toho, na koho její termín čeká. */
    public function linkedRecords(): array
    {
        return ['job_id'];
    }
}
