<?php

namespace App\Domain\Calendar;

use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

/**
 * Úplný aktuální stav kalendáře jedné firmy pro požadovaný rozsah. Volající dodá
 * nastavení firmy i všechny překážky; chybějící zdroj se nesmí vydávat za prázdný.
 */
final readonly class CalendarSnapshot
{
    public WorkingHours $workingHours;

    /**
     * @param  array<mixed>  $week  pracovní doba podle WorkingHours::fromArray
     * @param  list<Appointment>  $appointments  všechny části termínů v rozsahu
     * @param  list<TimeRange>  $busyTimes  obsazeno v rozsahu
     * @param  list<Absence>  $absences  nepřítomnosti zasahující do rozsahu
     */
    public function __construct(
        public Timezone $timezone,
        array $week,
        public int $surveyMinutes,
        public array $appointments,
        public array $busyTimes,
        public array $absences,
    ) {
        if ($surveyMinutes < 1) {
            throw new InvalidArgumentException('Délka zaměření musí být kladný počet minut.');
        }
        self::requireList($appointments, Appointment::class);
        self::requireList($busyTimes, TimeRange::class);
        self::requireList($absences, Absence::class);
        $this->workingHours = WorkingHours::fromArray($timezone, $week);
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
