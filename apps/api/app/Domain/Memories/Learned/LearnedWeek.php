<?php

namespace App\Domain\Memories\Learned;

use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use App\Domain\Memories\Recall\Subjects\RecallSubjects;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Co se Bára za týden naučila (#286, K5 v návrhu §11.1: zlepšování musí být vidět). Týden končí
 * v pátek v 18:00 v pásmu firmy a shrnutí za něj dostane každý člen do svého rozhovoru.
 *
 * Komu co: člen dostane to, co mu Bára ukáže i ve výpisu paměti (posluchač {@see MemoryAudience::member()}
 * přes {@see HeldMemories}): paměť firmy a z pamětí o řemeslníkovi jen tu o sobě, nikdy zvyky kolegy.
 * Co Bára mezitím zapomněla nebo opravila, ve shrnutí není; shrnutí drží jen ID a co z nich Bára
 * ještě drží, se čte při každém zobrazení ({@see self::held()}).
 */
final readonly class LearnedWeek
{
    /** Kdy týden končí: pátek v 18:00 v pásmu firmy (rozhodnutí zakladatele 10. 11. 2026 v #286: „Pátek 18:00 (Recommended)“). */
    private const int END_WEEKDAY = 5;

    private const string END_TIME = '18:00';

    /** Jak dlouho po konci týdne se shrnutí ještě dožene (moje volba, #286); v sobotu ráno už ne. */
    private const int CATCH_UP_HOURS = 6;

    public function __construct(private RecallSubjects $subjects) {}

    /**
     * Týden `[from, until)`, jehož shrnutí je v `$now` na řadě, s dnem konce jako klíčem; `null`,
     * když konec týdne není nejvýš {@see self::CATCH_UP_HOURS} hodin za námi.
     *
     * @return array{from: CarbonImmutable, until: CarbonImmutable, week: string}|null
     */
    public function due(Timezone $timezone, CarbonImmutable $now): ?array
    {
        $end = $timezone->localDate($now);
        while ($end->dayOfWeek() !== self::END_WEEKDAY) {
            $end = $end->previous();
        }
        $until = self::endOf($timezone, $end);
        if ($until > $now) {
            return null;
        }
        if ($now > $until->addHours(self::CATCH_UP_HOURS)) {
            return null;
        }
        $start = $end;
        foreach (range(1, 7) as $day) {
            $start = $start->previous();
        }

        return ['from' => self::endOf($timezone, $start), 'until' => $until, 'week' => (string) $end];
    }

    /**
     * Od kdy může být paměť v kterémkoli týdnu, jehož shrnutí je v `$now` na řadě: hrubá hranice
     * pro výběr firem, pásmo firmy ji nezužuje.
     */
    public static function since(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subDays(8)->subHours(self::CATCH_UP_HOURS);
    }

    /**
     * ID pamětí, které si Bára v týdnu zapamatovala a člen `$userId` je smí vidět, od nejstarší.
     *
     * @param  array{from: CarbonImmutable, until: CarbonImmutable}  $week
     * @return list<string>
     */
    public function learned(string $userId, array $week): array
    {
        /** @var list<string> $ids */
        $ids = HeldMemories::for(MemoryAudience::member($userId))
            ->where('created_at', '>=', $week['from']->format('Y-m-d H:i:s.uP'))
            ->where('created_at', '<', $week['until']->format('Y-m-d H:i:s.uP'))
            ->orderBy('created_at')->orderBy('id')->pluck('id')->all();

        return $ids;
    }

    /**
     * Z pamětí `$ids` ty, které Bára pro člena `$userId` pořád drží, jako položky shrnutí v pořadí
     * `$ids`: ID, věta, o kom nebo o čem je, odkud to Bára ví a kdy si to zapamatovala (čas
     * v pásmu firmy). Text paměti je beze změny; kód ho nečte ani neskloňuje. Adresu záznamu z ID
     * skládá ten, kdo zná Šuplík.
     *
     * @param  list<string>  $ids
     * @return list<array{id: string, text: string, about: string|null, origin: string, remembered_at: string}>
     */
    public function held(string $userId, array $ids, Timezone $timezone): array
    {
        $memories = HeldMemories::for(MemoryAudience::member($userId))->whereIn('id', $ids)->get()->keyBy('id');
        $memories->loadMissing(array_merge(...array_map(fn (RecallSubject $subject): array => $subject->namedFrom(), $this->subjects->all())));

        return array_values(array_map(fn (Memory $memory): array => [
            'id' => $memory->id,
            'text' => (string) $memory->text,
            'about' => $this->subjects->nameOf($memory),
            'origin' => $memory->origin->value,
            'remembered_at' => IsoTimeRange::instantIn($memory->created_at, $timezone),
        ], array_filter(array_map(fn (string $id): ?Memory => $memories->get($id), $ids))));
    }

    private static function endOf(Timezone $timezone, LocalDate $date): CarbonImmutable
    {
        [$at] = $timezone->day($date)->occurrences(LocalTime::fromString(self::END_TIME));

        return $at;
    }
}
