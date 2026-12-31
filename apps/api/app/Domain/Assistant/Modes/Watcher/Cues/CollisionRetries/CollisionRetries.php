<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Events\Consumer;
use App\Domain\Events\Cueing;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Rooms\Outbound\QuietHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Ztuhlý slot srážky hlídá kód (#352, část 4c, rozhodnutí orchestrátora; systém nad agentem): srážka bez karty
 * nezůstane bez řešení jen proto, že myslící tah po události srážky kartu nezaložil (tah selhal, model řešení
 * nenavrhl). Podržení, které čeká na řemeslníka, nemá `hold_expiring`, takže jiný podnět by nepřišel.
 *
 * Po `appointment.requested` se srážkou založí nad týmž subjektem odložené podněty `timer` ({@see CollisionRetry}):
 * pokusy myšlení a závěrečnou kontrolu, která už nebudí. Podržení, které čeká na řemeslníka, má lhůtu
 * (`hold_expires_at`, `ExpireHold`), po které se uvolní; závěrečná kontrola proto přijde s rezervou
 * `assistant.cues.collision_notice_reserve_minutes` před nejbližší lhůtou podržení srážky, a když je lhůta moc blízko,
 * zbude jen ona (review #1345, S1). Srážku z noci vezme myšlení až ráno (`NightGuard`, #2472), čas pokusů proto běží od rána.
 * Jestli pokus pustit, rozhoduje stráž `collision_retry` (modul v registru stráží podnětů): když mezitím srážku
 * vyřešila karta, srážka skončila nebo ji nese novější událost, řadu zahodí. Když zahodí závěrečnou kontrolu, protože
 * karta pořád není, řemeslník dostane oznámení stávající cestou (`notice` k termínu, {@see CollisionNotice}), i bez
 * povolení oblasti. Klíč oznámení je z dvojice termínů, takže k jedné srážce přijde jednou (S3).
 */
final readonly class CollisionRetries implements Consumer
{
    public function __construct(
        private Actions $actions,
        private NoticeOnce $notices,
        private AssistantPersonas $personas,
        private EventTypes $types,
        private EventLog $events,
    ) {}

    public function name(): string
    {
        return 'assistant.collision_retries';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->is(AppointmentRequested::class)) {
            $this->schedule($event);
        } elseif ($event->is(CueUpdated::class) && ($event->payload['drop_reason'] ?? null) === CueDropReason::CollisionUnresolved->value) {
            $this->notify($event);
        }
    }

    private function schedule(StoredEvent $event): void
    {
        $type = $this->types->named($event->type);
        $subject = $type instanceof Cueing ? $type->cueSubject($event) : null;
        $other = $event->payload['collides_with_appointment_id'] ?? null;
        if (! is_string($other) || $subject === null) {
            return;
        }
        $timezone = Company::current()->timezone;
        $times = CollisionRetry::dueTimes(
            QuietHours::nightOver(Company::current(), CarbonImmutable::now()),
            Config::integer('assistant.cues.collision_retry_minutes'),
            Config::integer('assistant.cues.collision_retry_min_minutes'),
            self::deadline($event->aggregateId, $other),
            Config::integer('assistant.cues.collision_notice_reserve_minutes'),
        );

        foreach ($times as $attempt => $dueAt) {
            $this->actions->run(Actor::system($event->companyId), new RecordCue(
                $subject->type,
                $subject->id,
                CueKind::Timer,
                CollisionRetry::sourceRef($event->id, $attempt),
                $dueAt->toIso8601ZuluString('microsecond'),
                (string) $timezone->localDate($dueAt),
            ));
        }
    }

    private function notify(StoredEvent $event): void
    {
        $sourceRef = AssistantCue::query()->whereKey($event->aggregateId)->value('source_ref');
        $retry = is_string($sourceRef) ? CollisionRetry::of($sourceRef) : null;
        $collision = $retry === null ? null : $this->events->findById($retry->eventId);
        $other = $collision?->payload['collides_with_appointment_id'] ?? null;
        if ($collision === null || ! is_string($other)) {
            return;
        }
        $pair = [$collision->aggregateId, $other];
        sort($pair);
        $this->notices->raise($event->companyId, AppointmentSubject::NAME, $collision->aggregateId, "appointments:{$pair[0]}:{$pair[1]}:collision_unresolved", About::always(AlwaysAlert::CustomerWaiting), fn (): string => CollisionNotice::text(
            $this->personas->of($event->companyId)->tradesmanAddress,
            self::deadline(...$pair),
            Company::current()->timezone,
        ));
    }

    /** Nejbližší lhůta podržení z dvojice, které čeká na řemeslníka; `null`, když žádné takové není. */
    private static function deadline(string $appointmentId, string $otherId): ?CarbonImmutable
    {
        $deadline = Appointment::query()->whereIn('id', [$appointmentId, $otherId])
            ->where('state', AppointmentState::AwaitingTradesman)->whereNotNull('hold_expires_at')->min('hold_expires_at');

        return is_string($deadline) ? CarbonImmutable::parse($deadline) : null;
    }
}
