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
 * Poradu v `due_at` budí plánovač. Do té doby čeká i se sloučenými podněty.
 */
final readonly class Briefings
{
    private const array TIMES = ['morning' => '07:00', 'evening' => '18:00'];

    public function __construct(private HolidayCalendar $holidays) {}

    public function morning(CarbonImmutable $now): RecordCue
    {
        return $this->next('morning', $now);
    }

    public function evening(CarbonImmutable $now): RecordCue
    {
        return $this->next('evening', $now);
    }

    public function isMorning(AssistantCue $cue): bool
    {
        return $cue->kind === CueKind::Clock && $cue->source_ref === self::sourceRef('morning', $cue->local_date);
    }

    /** @return list<RecordCue> Porady dne firmy, včetně dnešní porady po jejím čase. */
    public function forToday(CarbonImmutable $now): array
    {
        $company = Company::current();
        $date = $company->timezone->localDate($now);

        return $this->isOpen($this->hours($company), $date) ? [
            $this->record($company, $date, 'morning'),
            $this->record($company, $date, 'evening'),
        ] : [];
    }

    private function next(string $period, CarbonImmutable $now): RecordCue
    {
        $company = Company::current();
        $hours = $this->hours($company);
        $date = $company->timezone->localDate($now);

        // Dní se projde konečně mnoho: každý další už zpracovanou poradu nemá.
        while (true) {
            $record = $this->record($company, $date, $period);
            if (CarbonImmutable::parse($record->dueAt) >= $now && $this->isOpen($hours, $date)
                && ! AssistantCue::query()->where('kind', CueKind::Clock)->where('source_ref', $record->sourceRef)
                    ->where('status', '!=', CueStatus::Pending)->exists()) {
                return $record;
            }

            $date = WorkingDays::next($hours, $date, $this->holidays) ?? $date->next();
        }
    }

    private function record(Company $company, LocalDate $date, string $period): RecordCue
    {
        // TODO(#260): čas porady má přijít z dohody briefing_time.
        [$dueAt] = $company->timezone->day($date)->occurrences(LocalTime::fromString(self::TIMES[$period]));

        return new RecordCue(CueSubject::COMPANY, $company->id, CueKind::Clock, self::sourceRef($period, (string) $date), $dueAt->toIso8601ZuluString('microsecond'), (string) $date);
    }

    private function hours(Company $company): WorkingHours
    {
        $week = CalendarSettings::query()->first()?->working_hours;

        return $week === null ? WorkingHours::default($company->timezone) : WorkingHours::fromArray($company->timezone, $week);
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
