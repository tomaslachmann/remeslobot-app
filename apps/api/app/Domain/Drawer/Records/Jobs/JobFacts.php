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
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Fakta o zakázce, ze kterých kód určí větu stavu ({@see JobSentence}), průběh
 * ({@see JobProgress}) a nabídku bez odpovědi ({@see UnansweredQuote}): jen data, nic z textu
 * (ADR 0041). Termíny se načtou naráz pro všechny zakázky stránky, ne dotazem na každý řádek;
 * jen nabídnutá zakázka přidá dva dotazy (kdy ji nabídli a jestli zákazník od té doby napsal).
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
     * 10. 11. 2026: „Jakákoli zpráva v místnosti“).
     *
     * TODO(#273): až bude agregát nabídky, čas je odeslání nabídky, ne změna stavu.
     *
     * @param  list<Job>  $jobs
     * @return array<string, array{quotedAt: CarbonImmutable, answeredAfterQuote: bool}>
     */
    private static function quoted(array $jobs): array
    {
        $quoted = array_values(array_filter($jobs, fn (Job $job) => $job->status === JobStatus::Quoted));
        $rooms = RoomCustomer::roomIdsOfPeople(array_values(array_unique(array_map(fn (Job $job) => $job->customer_person_id, $quoted))));
        $events = app(EventLog::class);
        $facts = [];

        foreach ($quoted as $job) {
            $at = $events->latest(JobStatusChanged::class, $job->id)->occurredAt ?? CarbonImmutable::instance($job->created_at ?? throw new LogicException("Zakázka {$job->id} nemá čas vzniku."));
            $room = $rooms[$job->customer_person_id] ?? null;
            $facts[$job->id] = [
                'quotedAt' => $at,
                'answeredAfterQuote' => $room !== null && RoomMessage::query()
                    ->where('room_id', $room)
                    ->where('direction', MessageDirection::Inbound->value)
                    // S posunem pásma a mikrosekundami: zpráva hned po nabídce je po ní.
                    ->where('created_at', '>', $at->format('Y-m-d H:i:s.uP'))
                    ->exists(),
            ];
        }

        return $facts;
    }
}
