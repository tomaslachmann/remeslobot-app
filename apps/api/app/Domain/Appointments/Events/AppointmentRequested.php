<?php

namespace App\Domain\Appointments\Events;

use App\Domain\Appointments\Booking\CollisionGuard;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Room;

/**
 * Termín čeká na stranu (`state`) s novým časem: nový termín (`initial`, podržení nebo nabídka),
 * návrh jiného času, nebo přesun domluveného termínu (`replaces_appointment_id`). `collides_with_appointment_id`
 * je jiný čekající termín pracovníka, který se s tímto časem překrývá a o kterém rozhodne
 * řemeslník otázkou (srážka, rozhodnutí 3; které termíny to jsou, říká {@see CollisionGuard::collision()}).
 */
final class AppointmentRequested implements ChangeNotice, Cueing, LinksAggregates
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

    public function noticeText(array $payload): string
    {
        return match (true) {
            $payload['replaces_appointment_id'] !== null => 'Zákazník chce domluvený termín přesunout. Původní termín platí, dokud přesun nepotvrdíš.',
            $payload['initial'] === true => 'Zákazník si vybral termín, čeká na tvoje potvrzení.',
            default => 'Zákazník navrhuje jiný čas termínu.',
        };
    }

    /**
     * Místnost zákazníka zakázky. Zákazník bez místnosti zatím podnět nemá; TODO(#500): podnět
     * k zakázce a stejné čtení i pro ostatní události termínu.
     */
    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{job_id: string} $payload schéma typu události */
        $payload = $event->payload;
        $customer = Job::query()->whereKey($payload['job_id'])->value('customer_person_id');
        $room = is_string($customer) ? Room::query()->where('person_id', $customer)->value('id') : null;

        return is_string($room) ? CueSubject::room($room) : null;
    }
}
