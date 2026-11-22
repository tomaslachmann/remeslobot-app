<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CollisionRetry\CollisionRetryGuard;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\Cueing;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Ztuhlý slot srážky hlídá kód (#352, část 4c, rozhodnutí orchestrátora; systém nad agentem): srážka bez karty
 * nezůstane bez řešení jen proto, že myslící tah po události srážky kartu nezaložil (tah selhal, model řešení
 * nenavrhl). Podržení, které čeká na řemeslníka, nemá `hold_expiring`, takže jiný podnět by nepřišel.
 *
 * Po `appointment.requested` se srážkou založí nad týmž subjektem odložené podněty `timer` po
 * `assistant.cues.collision_retry_minutes` ({@see CollisionRetry}): dva pokusy myšlení a poslední, který už nebudí.
 * Podržení, které čeká na řemeslníka, má lhůtu (`hold_expires_at`, `ExpireHold`), po které se uvolní; poslední pokus
 * proto přijde nejpozději `assistant.cues.collision_notice_reserve_minutes` před nejbližší lhůtou podržení srážky
 * (review #1343, upřesnění k 4c). Oznámení dostane řemeslník i bez povolení oblasti.
 * Jestli pokus pustit, rozhoduje stráž ({@see CollisionRetryGuard}): když mezitím karta srážky vznikla nebo srážka
 * skončila, podnět zahodí. Když zahodí poslední pokus, protože karta pořád není, řemeslník dostane oznámení
 * stávající cestou (`notice` k termínu): věta z kódu, bez návrhu řešení. Klíče jsou z ID události a podnětu,
 * takže opakované zpracování nic nezdvojí.
 */
final readonly class CollisionRetries implements Consumer
{
    public const string NOTICE = 'Dva čekající termíny se kryjí a čekají na tvoje rozhodnutí; návrh řešení srážky nevznikl.';

    public function __construct(
        private Actions $actions,
        private ConsumerActions $consumerActions,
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
        if (! is_string($event->payload['collides_with_appointment_id'] ?? null) || $subject === null) {
            return;
        }
        $timezone = Company::current()->timezone;
        $deadline = Appointment::query()->whereIn('id', [$event->aggregateId, $event->payload['collides_with_appointment_id']])
            ->where('state', AppointmentState::AwaitingTradesman)->whereNotNull('hold_expires_at')->min('hold_expires_at');
        $times = CollisionRetry::dueTimes(
            CarbonImmutable::now(),
            Config::integer('assistant.cues.collision_retry_minutes'),
            is_string($deadline) ? CarbonImmutable::parse($deadline) : null,
            Config::integer('assistant.cues.collision_notice_reserve_minutes'),
        );

        foreach ($times as $i => $dueAt) {
            $attempt = $i + 1;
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
        if ($collision === null) {
            return;
        }
        $key = "appointment:{$collision->aggregateId}:collision_unresolved:{$event->aggregateId}";
        $this->consumerActions->run(Actor::system($event->companyId), new RaiseProposal('notice', AppointmentSubject::NAME, $collision->aggregateId, ['text' => self::NOTICE], $key), $key);
    }
}
