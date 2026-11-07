<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Briefings;

use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalTime;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;
use LogicException;

final readonly class Briefings
{
    public function __construct(private HolidayCalendar $holidays) {}

    public function morning(CarbonImmutable $now): RecordCue
    {
        return $this->next('morning', '07:00', $now);
    }

    public function evening(CarbonImmutable $now): RecordCue
    {
        return $this->next('evening', '18:00', $now);
    }

    public function isMorning(AssistantCue $cue): bool
    {
        return $cue->kind === CueKind::Clock && $cue->source_ref === self::sourceRef('morning', $cue->local_date);
    }

    private function next(string $period, string $time, CarbonImmutable $now): RecordCue
    {
        $company = Company::current();
        $zone = $company->timezone;
        $week = CalendarSettings::query()->first()?->working_hours;
        $hours = $week === null ? WorkingHours::default($zone) : WorkingHours::fromArray($zone, $week);
        $date = $zone->localDate($now);
        // TODO(#260): čas porady má přijít z dohody briefing_time.
        $localTime = LocalTime::fromString($time);

        for ($attempt = 0; $attempt < 366; $attempt++) {
            [$dueAt] = $zone->day($date)->occurrences($localTime);
            $ref = self::sourceRef($period, (string) $date);
            if ($dueAt >= $now && $hours->on($date, $this->holidays) !== []
                && ! AssistantCue::query()->where('kind', CueKind::Clock)->where('source_ref', $ref)
                    ->where('status', '!=', CueStatus::Pending)->exists()) {
                return new RecordCue(CueSubject::COMPANY, $company->id, CueKind::Clock, $ref, $dueAt->toIso8601ZuluString('microsecond'), (string) $date);
            }

            $date = WorkingDays::next($hours, $date, $this->holidays)
                ?? throw new LogicException('Porada nemá další pracovní den.');
        }

        throw new LogicException('Porada nemá další volný termín.');
    }

    private static function sourceRef(string $period, string $date): string
    {
        return "briefing:{$period}:{$date}";
    }
}
