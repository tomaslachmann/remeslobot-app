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
use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * Najde poradu, do které se dá sloučit: nejbližší ještě nezpracovanou v pracovní den firmy, jedna
 * porada na firmu podle firemního týdne. Vrací akci, která ji najde nebo založí (`source_ref`).
 *
 * TODO(#534): poradu v `due_at` budí plánovač. Do té doby čeká i se sloučenými podněty.
 */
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

        // Dní se projde konečně mnoho: každý další už zpracovanou poradu nemá.
        while (true) {
            [$dueAt] = $zone->day($date)->occurrences($localTime);
            $ref = self::sourceRef($period, (string) $date);
            if ($dueAt >= $now && $this->isOpen($hours, $date)
                && ! AssistantCue::query()->where('kind', CueKind::Clock)->where('source_ref', $ref)
                    ->where('status', '!=', CueStatus::Pending)->exists()) {
                return new RecordCue(CueSubject::COMPANY, $company->id, CueKind::Clock, $ref, $dueAt->toIso8601ZuluString('microsecond'), (string) $date);
            }

            $date = WorkingDays::next($hours, $date, $this->holidays) ?? $date->next();
        }
    }

    /** Pracovní den. Bez pracovního dne do roka (prázdný týden) stačí kalendářní: konzument firmy se kvůli tomu nesmí zastavit (ADR 0038). */
    private function isOpen(WorkingHours $hours, LocalDate $date): bool
    {
        return $hours->on($date, $this->holidays) !== [] || WorkingDays::next($hours, $date, $this->holidays) === null;
    }

    private static function sourceRef(string $period, string $date): string
    {
        return "briefing:{$period}:{$date}";
    }
}
