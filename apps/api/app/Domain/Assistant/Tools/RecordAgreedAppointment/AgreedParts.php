<?php

namespace App\Domain\Assistant\Tools\RecordAgreedAppointment;

use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Kinds\KindRule;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\InputTimes;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\CalendarSnapshot;
use App\Domain\Calendar\CompanyCalendar;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use InvalidArgumentException;

/**
 * Části domluveného termínu ze vstupu `record_agreed_appointment`: den po dni (`date`, `from_time`, `to_time` v pásmu
 * firmy), jak je model z věty řemeslníka vyčetl. Co věta neřekla, doplní kalendář člena (#1164, převzato do #1599):
 * den bez času je jeho pracovní doba toho dne (od začátku prvního úseku do konce posledního), začátek bez konce má
 * délku, kterou určuje druh termínu ({@see KindRule::offeredMinutes()}: zaměření podle nastavení firmy). Když druh
 * délku neurčuje (práce), skončí začátek bez konce s konci pracovní doby toho dne, pokud termín pokračuje dalším dnem
 * („od pondělí 7:00 do středy“); u posledního dne konec znám není a model se zeptá (rozhodnutí orchestrátora
 * z review #1778, L4). Podle druhu se tu nevětví.
 *
 * Kalendář se čte jen tehdy, když ho některá část potřebuje, a jednou pro všechny dny. Čte se ve firmě volajícího.
 */
final readonly class AgreedParts
{
    public const string INVALID_PARTS = 'Termín se nezapsal: parts musí mít aspoň jeden den a nejvýš '.InputDays::MAX_DAYS.' dní, každý s date ve tvaru RRRR-MM-DD.';

    public const string INVALID_TIMES = 'Termín se nezapsal: čas %s nesedí. from_time a to_time jsou HH:MM v pásmu firmy, začátek před koncem (konec dne je 24:00); bez času pošli oba null.';

    /** Začátek bez konce u druhu, který délku neurčuje (práce): věta „Do kdy to mám blokovat?“ (zakladatel k #269 přes manažera). */
    public const string NO_END = 'Termín se nezapsal: v %s chybí konec a tenhle druh termínu žádnou délku nemá. Zeptej se ho: „Do kdy to mám blokovat?“';

    /** Začátek bez konce u dne, po kterém termín pokračuje, je až po konci pracovní doby toho dne (review #1778, L7). */
    public const string AFTER_WORKING_DAY = 'Termín se nezapsal: v %s začíná až po konci pracovní doby toho dne, tak nevím, do kdy ho ten den blokovat. Zeptej se ho, do kdy ten den, a pošli to_time.';

    public const string NO_WORKING_DAY = 'Termín se nezapsal: %s nemá pracovní dobu (víkend, svátek nebo volný den), tak nevím, kdy blokovat. Zeptej se ho na čas.';

    public const string NO_CALENDAR = 'Termín se nezapsal: firma nemá nastavenou pracovní dobu, tak nevím, kdy blokovat. Zeptej se ho na přesný čas od–do.';

    /**
     * Schéma `parts` pro model, jediné pro zápis, nabídku i přesun termínu (review #1920 S4); nástroj dosadí jen popis.
     *
     * @return array<string, mixed>
     */
    public static function schema(string $description): array
    {
        $time = ['type' => ['string', 'null'], 'description' => 'HH:MM, nebo null.'];

        return ['type' => 'array', 'description' => $description, 'items' => [
            'type' => 'object',
            'properties' => ['date' => ['type' => 'string', 'description' => 'Den RRRR-MM-DD.'], 'from_time' => $time, 'to_time' => $time],
            'required' => ['date', 'from_time', 'to_time'],
            'additionalProperties' => false,
        ]];
    }

    public function __construct(private CompanyCalendar $calendar, private AppointmentKinds $kinds, private HolidayCalendar $holidays) {}

    /**
     * Části termínu po sobě, nebo instruktivní chyba pro model.
     *
     * @return non-empty-list<TimeRange>|string
     */
    public function of(AppointmentKind $kind, mixed $parts, string $worker, Timezone $timezone): array|string
    {
        $days = self::days($parts);
        if ($days === null) {
            return self::INVALID_PARTS;
        }
        $snapshot = null;
        $ranges = [];
        foreach ($days as $index => [$date, $from, $to]) {
            $needsCalendar = $to === null;
            if ($needsCalendar && $snapshot === null) {
                $snapshot = $this->calendar->snapshot($worker, $timezone->days($days[0][0], $days[array_key_last($days)][0]));
                if (! $snapshot instanceof CalendarSnapshot) {
                    return self::NO_CALENDAR;
                }
            }
            $range = match (true) {
                $from === null && $to === null => $this->workingDay($snapshot, $date),
                $to === null => $this->fromStart($snapshot, $kind, $date, $from, $timezone, $index < count($days) - 1),
                default => InputTimes::range($date, $from, $to, $timezone) ?? sprintf(self::INVALID_TIMES, (string) $date),
            };
            if (is_string($range)) {
                return $range;
            }
            $ranges[] = $range;
        }

        return $ranges;
    }

    /**
     * Dny vstupu seřazené podle data: [den, začátek, konec], nebo `null`, když vstup nemá tvar.
     *
     * @return non-empty-list<array{LocalDate, mixed, mixed}>|null
     */
    private static function days(mixed $parts): ?array
    {
        if (! is_array($parts) || $parts === [] || count($parts) > InputDays::MAX_DAYS) {
            return null;
        }
        $days = [];
        foreach ($parts as $part) {
            if (! is_array($part)) {
                return null;
            }
            try {
                $date = LocalDate::fromString(is_string($part['date'] ?? null) ? $part['date'] : '');
            } catch (InvalidArgumentException) {
                return null;
            }
            $days[] = [$date, $part['from_time'] ?? null, $part['to_time'] ?? null];
        }
        usort($days, fn (array $a, array $b): int => $a[0]->compare($b[0]));

        return $days;
    }

    /** Pracovní doba dne od začátku prvního úseku do konce posledního (přestávka se neodečítá: termín je celý den). */
    private function workingDay(?CalendarSnapshot $snapshot, LocalDate $date): TimeRange|string
    {
        $ranges = $snapshot?->workingHours->on($date, $this->holidays) ?? [];

        return $ranges === [] ? sprintf(self::NO_WORKING_DAY, (string) $date) : new TimeRange($ranges[0][0], $ranges[array_key_last($ranges)][1]);
    }

    /**
     * Začátek bez konce: délka druhu; bez ní konec pracovní doby dne, když termín pokračuje dalším dnem (`$continues`),
     * jinak otázka na konec. Začátek po konci pracovní doby je otázka na konec toho dne.
     */
    private function fromStart(?CalendarSnapshot $snapshot, AppointmentKind $kind, LocalDate $date, mixed $from, Timezone $timezone, bool $continues): TimeRange|string
    {
        $start = InputTimes::start($date, $from, $timezone);
        if ($start === null || $snapshot === null) {
            return sprintf(self::INVALID_TIMES, (string) $date);
        }
        $minutes = $this->kinds->of($kind)->offeredMinutes($snapshot);
        if ($minutes !== null) {
            return new TimeRange($start, $start->addMinutes($minutes));
        }
        if (! $continues) {
            return sprintf(self::NO_END, (string) $date);
        }
        $day = $this->workingDay($snapshot, $date);

        return match (true) {
            is_string($day) => $day,
            $day->end <= $start => sprintf(self::AFTER_WORKING_DAY, (string) $date),
            default => new TimeRange($start, $day->end),
        };
    }
}
