<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Appointments\Side;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Drawer\Records\Jobs\Sentences\JobSentence;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\Events\JobStatusChanged;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Fakta o zakázce, ze kterých kód určí větu stavu ({@see JobSentence}), průběh
 * ({@see JobProgress}) a nabídku bez odpovědi ({@see UnansweredQuote}): jen data, nic z textu
 * (ADR 0041). Všechno se načte naráz pro celou stránku, ne dotazem na každý řádek: počet dotazů
 * nezávisí na tom, kolik zakázek, termínů a nabídek na stránce je.
 */
final readonly class JobFacts
{
    /**
     * @param  list<Side>  $awaitedSides  strany, na které čeká některý termín zakázky
     * @param  list<TimeRange>  $plannedParts  části domluvených termínů zakázky, všech členů firmy
     * @param  CarbonImmutable|null  $quotedAt  kdy zakázka přešla do stavu nabídnuto; `null`, když nabídnutá není
     * @param  bool  $answeredAfterQuote  přišla od té doby do místnosti zákazníka nějaká zpráva
     */
    public function __construct(
        public JobStatus $status,
        public array $awaitedSides,
        public array $plannedParts = [],
        public ?CarbonImmutable $quotedAt = null,
        public bool $answeredAfterQuote = false,
    ) {}

    /** Čeká některý termín zakázky (podržení, nabídnutý čas, přesun) na stranu `$side`? */
    public function awaits(Side $side): bool
    {
        return in_array($side, $this->awaitedSides, true);
    }

    /**
     * Fakta zakázek ve firmě z `CompanyContext::run()` (RLS).
     *
     * TODO(#596): domluvené termíny jsou všech členů firmy; s rolemi se omezí podle toho, kdo čte.
     *
     * @param  list<Job>  $jobs
     * @return array<string, self> podle ID zakázky
     */
    public static function load(array $jobs): array
    {
        if ($jobs === []) {
            return [];
        }
        $sides = [];
        $parts = [];
        $appointments = Appointment::query()->with('days')
            ->whereIn('job_id', array_map(fn (Job $job) => $job->id, $jobs))
            ->whereIn('state', [...array_column(Side::awaitingStates(), 'value'), AppointmentState::Agreed->value])
            ->get(['id', 'job_id', 'state']);
        foreach ($appointments as $appointment) {
            foreach (Side::cases() as $side) {
                if ($side->awaiting() === $appointment->state) {
                    $sides[$appointment->job_id][$side->value] = $side;
                }
            }
            if ($appointment->state === AppointmentState::Agreed) {
                $parts[$appointment->job_id] = [...($parts[$appointment->job_id] ?? []), ...$appointment->days->map(fn (AppointmentDay $day) => $day->during())->all()];
            }
        }

        $quoted = self::quoted($jobs);
        $facts = [];
        foreach ($jobs as $job) {
            $facts[$job->id] = new self($job->status, array_values($sides[$job->id] ?? []), $parts[$job->id] ?? [], ...($quoted[$job->id] ?? []));
        }

        return $facts;
    }

    /**
     * Kdy nabídnuté zakázky přešly do stavu nabídnuto (poslední změna stavu, u zakázky založené
     * rovnou jako nabídnutá její vznik) a jestli od té doby do místnosti zákazníka přišla zpráva.
     * Odpověď je jakákoli příchozí zpráva, i od kontaktní osoby; obsah se nečte (zakladatel
     * 10. 11. 2026: „Jakákoli zpráva v místnosti“). Pro celou stránku naráz dvěma dotazy: poslední
     * změny stavu a poslední příchozí zprávy v místnostech zákazníků.
     *
     * Čas změny stavu má v logu přesnost na sekundu (databáze ho zaokrouhlí, i nahoru), zpráva
     * na mikrosekundy. Zpráva do půl sekundy kolem nabídky tak může vyjít na špatnou stranu. Na
     * nabídku ale nikdo neodpoví do půl sekundy a ztlumení se rozhoduje po 14 dnech, proto se
     * přesnost nevyrovnává (rozhodnutí v 1. kole recenze); testy dávají zprávám výslovný čas.
     *
     * TODO(#1295): čas „nabídnuto“ je zatím změna stavu zakázky; má to být odeslání poslední verze nabídky
     * (`quote_revisions.sent_at`).
     *
     * @param  list<Job>  $jobs
     * @return array<string, array{quotedAt: CarbonImmutable, answeredAfterQuote: bool}>
     */
    private static function quoted(array $jobs): array
    {
        $quoted = array_values(array_filter($jobs, fn (Job $job) => $job->status === JobStatus::Quoted));
        if ($quoted === []) {
            return [];
        }
        $changes = app(EventLog::class)->latestOf(JobStatusChanged::class, array_map(fn (Job $job) => $job->id, $quoted));
        $written = RoomCustomer::lastInboundOfPeople(array_values(array_unique(array_map(fn (Job $job) => $job->customer_person_id, $quoted))));
        $facts = [];

        foreach ($quoted as $job) {
            $at = $changes[$job->id]->occurredAt ?? CarbonImmutable::instance($job->created_at ?? throw new LogicException("Zakázka {$job->id} nemá čas vzniku."));
            $last = $written[$job->customer_person_id] ?? null;
            $facts[$job->id] = ['quotedAt' => $at, 'answeredAfterQuote' => $last !== null && $last > $at];
        }

        return $facts;
    }
}
