<?php

namespace App\Domain\Calendar;

use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

/** Úplný stav kalendáře jednoho člena pro rozsah coverage. */
final readonly class CalendarSnapshot
{
    public WorkingHours $workingHours;

    public SurveyLength $surveyMinutes;

    /**
     * @param  array<mixed>  $week
     * @param  list<BookedTime>  $appointments
     * @param  list<TimeRange>  $busyTimes
     * @param  list<Absence>  $absences
     */
    public function __construct(
        public string $workerUserId,
        public Timezone $timezone,
        array $week,
        int $surveyMinutes,
        public TimeRange $coverage,
        public array $appointments,
        public array $busyTimes,
        public array $absences,
    ) {
        $this->surveyMinutes = new SurveyLength($surveyMinutes);
        self::requireList($appointments, BookedTime::class);
        self::requireList($busyTimes, TimeRange::class);
        self::requireList($absences, Absence::class);
        $this->workingHours = WorkingHours::fromArray($timezone, $week);
    }

    /**
     * Týž snímek s jinými termíny: podržení času počítá volná okna jen proti domluveným
     * termínům, protože čekající podržení se navzájem neblokují (#27, rozhodnutí 3).
     *
     * @param  list<BookedTime>  $appointments
     */
    public function withAppointments(array $appointments): self
    {
        return new self($this->workerUserId, $this->timezone, $this->workingHours->toArray(), $this->surveyMinutes->value, $this->coverage, $appointments, $this->busyTimes, $this->absences);
    }

    /** @param array<mixed> $items @param class-string $type */
    private static function requireList(array $items, string $type): void
    {
        if (! array_is_list($items)) {
            throw new InvalidArgumentException('Záznamy kalendáře musí být seznam.');
        }
        foreach ($items as $item) {
            if (! $item instanceof $type) {
                throw new InvalidArgumentException("Záznam kalendáře musí být {$type}.");
            }
        }
    }
}
