<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\CollisionRetry;

use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries\CollisionRetries;
use App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries\CollisionRetry;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\PendingResolutions;
use Carbon\CarbonImmutable;

/**
 * Pokus o kartu srážky ({@see CollisionRetries}) pustí k myšlení, jen když srážka pořád stojí a karta k ní není.
 * Řada pokusů skončí (`collision_settled`), když:
 * - se termín události s druhým termínem už jako čekající nekryje (domluva, uvolnění, posun mimo);
 * - kterýkoli z obou termínů má novější `appointment.requested` (nový čas): ta srážku buď nese a založila
 *   vlastní řadu, nebo podle jediné definice srážkou už není; k jedné dvojici tak běží nejvýš jedna řada
 *   (review #1345, S3);
 * - srážku řeší karta ({@see PendingResolutions::settledSince()}: čekající, nebo přijatá po události).
 * Závěrečnou kontrolu zahodí s `collision_unresolved` a oznámení řemeslníkovi pošle {@see CollisionRetries}.
 * Ostatních podnětů se netýká. V registru stráží je první (viz `WatcherServiceProvider`).
 */
final readonly class CollisionRetryGuard implements CueGuard
{
    public function __construct(private EventLog $events, private StoredAppointments $appointments, private PendingResolutions $resolutions) {}

    public function name(): string
    {
        return 'collision_retry';
    }

    public function kinds(): array
    {
        return [CueKind::Timer];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $retry = CollisionRetry::of($cue->source_ref);
        if ($retry === null) {
            return null;
        }
        $event = $this->events->findById($retry->eventId);
        $other = $event?->payload['collides_with_appointment_id'] ?? null;
        if ($event === null || ! is_string($other) || $this->settled($event, $other)) {
            return CueVerdict::drop(CueDropReason::CollisionSettled);
        }

        return $retry->exhausted() ? CueVerdict::drop(CueDropReason::CollisionUnresolved) : null;
    }

    private function settled(StoredEvent $event, string $otherId): bool
    {
        $id = $event->aggregateId;
        if (! in_array($otherId, $this->appointments->pendingOverlaps([$id])[$id] ?? [], true)) {
            return true;
        }
        foreach ($this->events->latestOf(AppointmentRequested::class, [$id, $otherId]) as $latest) {
            if ($latest->seq > $event->seq) {
                return true;
            }
        }

        return $this->resolutions->settledSince($id, $otherId, $event->occurredAt);
    }
}
