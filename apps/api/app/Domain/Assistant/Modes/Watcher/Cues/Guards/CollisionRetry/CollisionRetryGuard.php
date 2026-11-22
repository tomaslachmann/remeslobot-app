<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\CollisionRetry;

use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries\CollisionRetries;
use App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries\CollisionRetry;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pokus o kartu srážky ({@see CollisionRetries}) pustí k myšlení, jen když srážka pořád stojí a karta k ní není.
 * Srážka skončila, když se termín události s druhým termínem už jako čekající nekryje (domluva, uvolnění, posun).
 * Karta k ní je, když čeká karta řešení srážky s kterýmkoli z obou termínů (k jedné srážce jedna karta, i u tří
 * zákazníků, {@see CollisionResolutionContent}), nebo taková karta vznikla po události (řemeslník ji už vyřídil).
 * Pak se podnět zahodí (`collision_settled`). Poslední pokus myšlení nebudí: když karta pořád není, zahodí ho
 * s `collision_unresolved` a oznámení řemeslníkovi pošle {@see CollisionRetries}. Ostatních podnětů se netýká.
 */
final readonly class CollisionRetryGuard implements CueGuard
{
    public function __construct(private EventLog $events, private StoredAppointments $appointments) {}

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
        if ($event === null || ! is_string($other) || $this->settled($event->aggregateId, $other, $event->occurredAt)) {
            return CueVerdict::drop(CueDropReason::CollisionSettled);
        }

        return $retry->exhausted() ? CueVerdict::drop(CueDropReason::CollisionUnresolved) : null;
    }

    private function settled(string $appointmentId, string $otherId, CarbonImmutable $since): bool
    {
        if (! in_array($otherId, $this->appointments->pendingOverlaps([$appointmentId])[$appointmentId] ?? [], true)) {
            return true;
        }
        $ids = [$appointmentId, $otherId];

        return Proposal::query()
            ->where('type', 'question')
            ->where('payload->kind', CollisionResolutionContent::NAME)
            ->where(fn (Builder $query) => $query->whereIn('payload->appointment_id', $ids)->orWhereIn('payload->other_appointment_id', $ids))
            ->where(fn (Builder $query) => $query->where('status', ProposalStatus::Pending->value)->orWhere('created_at', '>=', $since))
            ->exists();
    }
}
