<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Notices\ChangeNotices;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\AppointmentItems;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Events\Cueing;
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
 * Řádek nese jméno události, kdo ji způsobil (`by`, druh aktéra), důvod z payloadu, je-li, a u změny, která je zprávou pro
 * řemeslníka, i větu „kdo a na kdy“ ({@see ChangeNotices}, stejné pravidlo jako oznámení řemeslníkovi): krok řemeslníka
 * větu o zákazníkovi nedostane. Kód text nečte, jen vybírá pole. Událost, nad kterou se Bára nezamýšlí (typ pro ni nemá
 * subjekt podnětu, třeba uvolnění po vráceném přiřazení), ve složce není: o té nemá komu nic říct (review #1329 L3).
 * Složka firmy ho nemá: termíny firmy jsou v její části termínů.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class AppointmentChanges implements ObservationSource
{
    public const string NAME = 'appointment_changes';

    /** Druh záznamu v odkazu řádku. */
    public const string REF_KIND = 'appointments';

    public function __construct(
        private EventLog $log,
        private EventTypes $types,
        private AppointmentItems $appointments,
        private ChangeNotices $notices,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $events = array_values(array_filter(
            $this->log->ofJobs(Appointment::AGGREGATE, $this->appointments->jobsOf($focus), $since, $limit),
            fn (StoredEvent $event): bool => $this->cues($event),
        ));
        $texts = $this->notices->textsOf($events);

        return array_map(function (StoredEvent $event) use ($timezone, $texts): array {
            $reason = $event->payload['reason'] ?? null;

            return [
                'at' => IsoTimeRange::instantIn($event->occurredAt, $timezone),
                'ref' => (new RecordAddress(self::REF_KIND, $event->aggregateId))->toString(),
                'event' => $event->type,
                'by' => $event->actorKind,
                ...(is_string($reason) ? ['reason' => $reason] : []),
                ...(isset($texts[$event->id]) ? ['what' => $texts[$event->id]] : []),
            ];
        }, $events);
    }

    /** Budí událost myšlení? Typ bez podnětu (nebo bez subjektu podnětu pro tuhle událost) do složky nepatří. */
    private function cues(StoredEvent $event): bool
    {
        $type = $this->types->named($event->type);

        return $type instanceof Cueing && $type->cueSubject($event) !== null;
    }
}
