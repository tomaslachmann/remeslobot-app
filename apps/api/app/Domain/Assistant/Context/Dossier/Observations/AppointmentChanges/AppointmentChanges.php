<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges;

use App\Domain\Appointments\Events\ChangeNotice;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Appointments\Notices\NoticedAppointments;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\AppointmentItems;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Postřeh „co se stalo s termíny“ (#231): události termínů na zakázkách ohniska složky (u člověka jeho otevřené
 * zakázky, {@see AppointmentItems::jobsOf()}), třeba blížící se lhůta, uvolnění i s důvodem, nebo změna od zákazníka.
 * Uvolněný termín v otevřených věcech není, a tak by se Bára o propadlém termínu jinak nedozvěděla; podnět jí řekne jen
 * to, že se něco stalo (ADR 0044: co se u subjektu stalo, ukáže složka).
 *
 * Řádek nese jméno události, kdo ji způsobil (`by`, druh aktéra), důvod z payloadu, je-li, a u změny, o které se řemeslník
 * dozvídá, i větu „kdo a na kdy“ z typu události ({@see ChangeNotice::noticeText()}); kód text nečte, jen vybírá pole.
 * Složka firmy ho nemá: termíny firmy jsou v její části termínů.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class AppointmentChanges implements ObservationSource
{
    public const string NAME = 'appointment_changes';

    /** Druh agregátu událostí termínu (`BelongsToAppointment::aggregate()`). */
    private const string AGGREGATE = 'appointment';

    /** Druh záznamu v odkazu řádku. */
    public const string REF_KIND = 'appointments';

    public function __construct(
        private EventLog $log,
        private EventTypes $types,
        private AppointmentItems $appointments,
        private NoticedAppointments $noticed,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $events = $this->log->ofJobs(self::AGGREGATE, $this->appointments->jobsOf($focus), $since, $limit);
        /** @var array<string, NoticedAppointment|null> $noticed */
        $noticed = [];

        return array_map(function (StoredEvent $event) use ($timezone, &$noticed): array {
            $type = $this->types->named($event->type);
            $what = null;
            if ($type instanceof ChangeNotice) {
                $noticed[$event->aggregateId] ??= $this->noticed->of($event->aggregateId);
                $what = $type->noticeText($event->payload, $noticed[$event->aggregateId]);
            }
            $reason = $event->payload['reason'] ?? null;

            return [
                'at' => IsoTimeRange::instantIn($event->occurredAt, $timezone),
                'ref' => (new RecordAddress(self::REF_KIND, $event->aggregateId))->toString(),
                'event' => $event->type,
                'by' => $event->actorKind,
                ...(is_string($reason) ? ['reason' => $reason] : []),
                ...($what === null ? [] : ['what' => $what]),
            ];
        }, $events);
    }
}
