<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AgreedOutsideApp;
use App\Domain\Appointments\Notices\ChangeNotices;
use App\Domain\Appointments\Notices\SkippedChangeNotice;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\SubjectJobs;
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
 * zakázky, {@see SubjectJobs}), třeba blížící se lhůta, uvolnění i s důvodem, nebo změna od zákazníka.
 * Uvolněný termín v otevřených věcech není, a tak by se Bára o propadlém termínu jinak nedozvěděla; podnět jí řekne jen
 * to, že se něco stalo (ADR 0044: co se u subjektu stalo, ukáže složka).
 *
 * Řádek nese jméno události, kdo ji způsobil (`by`, druh aktéra), důvod z payloadu, je-li, a u změny, která je zprávou pro
 * řemeslníka, i větu „kdo a na kdy“ ({@see ChangeNotices}; o té mu řekne myšlení, #231): krok řemeslníka
 * větu o zákazníkovi nedostane. Změna, o které řemeslník už dostal oznámení od kódu, protože její podnět stráž zahodila
 * nebo sloučila ({@see SkippedChangeNotice}), nebo protože ji Bára udělala sama podle dohody a hned mu to řekla (uvolnění nepotvrzeného termínu, #231), nese `tradesman_notified` (review #1344 L2). Domluva, kterou řemeslník zapsal
 * mimo aplikaci, nese `agreed_outside_app` ({@see AgreedOutsideApp}, #1598): zákazník termín zná. Kód text nečte, jen vybírá pole. Událost, nad kterou se Bára nezamýšlí (typ pro ni nemá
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
        private SubjectJobs $jobs,
        private ChangeNotices $notices,
        private SkippedChangeNotice $skipped,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $cues = [];
        $events = array_values(array_filter(
            $this->log->ofJobs(Appointment::AGGREGATE, $this->jobs->ids($focus), $since, $limit),
            function (StoredEvent $event) use (&$cues): bool {
                return $this->cues($event, $cues);
            },
        ));
        $texts = $this->notices->textsOf($events);
        $notified = $this->skipped->notified($events);

        return array_map(function (StoredEvent $event) use ($timezone, $texts, $notified): array {
            $reason = $event->payload['reason'] ?? null;

            return [
                'at' => IsoTimeRange::instantIn($event->occurredAt, $timezone),
                'ref' => (new RecordAddress(self::REF_KIND, $event->aggregateId))->toString(),
                'event' => $event->type,
                'by' => $event->actorKind,
                ...(is_string($reason) ? ['reason' => $reason] : []),
                ...(isset($texts[$event->id]) ? ['what' => $texts[$event->id]] : []),
                ...(isset($notified[$event->id]) ? ['tradesman_notified' => true] : []),
                ...(AgreedOutsideApp::marks($event) ? ['agreed_outside_app' => true] : []),
            ];
        }, $events);
    }

    /**
     * Budí událost myšlení? Typ bez podnětu (nebo bez subjektu podnětu pro tuhle událost) do složky nepatří. Subjekt podnětu
     * hledá místnost zákazníka zakázky, proto si výsledek v rámci jedné složky pamatuje podle typu, zakázky a důvodu
     * (review #1329 kolo 2, L1): běžná složka se databáze zeptá jednou na typ, ne na každou událost.
     *
     * @param  array<string, bool>  $cues
     */
    private function cues(StoredEvent $event, array &$cues): bool
    {
        $reason = $event->payload['reason'] ?? null;
        $jobId = $event->payload['job_id'] ?? null;
        $key = $event->type.'|'.(is_string($jobId) ? $jobId : '').'|'.(is_string($reason) ? $reason : '');
        if (! array_key_exists($key, $cues)) {
            $type = $this->types->named($event->type);
            $cues[$key] = $type instanceof Cueing && $type->cueSubject($event) !== null;
        }

        return $cues[$key];
    }
}
