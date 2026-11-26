<?php

namespace App\Domain\Calendar;

use App\Domain\Calendar\Internal\CalendarRecords;

/**
 * Pracovní doba, jak platí teď: firemní týden s verzí a délkou zaměření (`null`, dokud ji nikdo nenastavil) a vlastní
 * doba člena, která firemní nahrazuje (`null`, když ji člen nemá). Čte se ve firmě volajícího. Sdílí ji nástroj, který
 * pracovní dobu čte, i ten, který ji navrhuje, aby oba viděli totéž.
 */
final readonly class WorkingHoursNow
{
    public function __construct(
        public ?WorkingWeek $company,
        public ?int $companyVersion,
        public int $surveyMinutes,
        public ?WorkingWeek $own,
        public ?int $ownVersion,
    ) {}

    /** Délka zaměření, dokud ji nikdo nenastavil: pracovní doba se z rozhovoru nastavuje bez ní (moje volba, implementace). */
    public const int DEFAULT_SURVEY_MINUTES = 60;

    /** @throws InvalidCalendarSettings uložený týden není platný */
    public static function read(string $workerUserId): self
    {
        $timezone = CalendarRecords::company()->timezone;
        $settings = CalendarSettings::query()->first();
        $override = CalendarMemberWorkingHours::query()->where('membership_id', CalendarRecords::activeMember($workerUserId)->id)->first();

        return new self(
            $settings === null ? null : WorkingWeek::of($timezone, $settings->working_hours),
            $settings?->version,
            $settings->survey_minutes ?? self::DEFAULT_SURVEY_MINUTES,
            $override?->working_hours === null ? null : WorkingWeek::of($timezone, $override->working_hours),
            $override?->version,
        );
    }

    /** Týden, který člen skutečně dodržuje: vlastní, jinak firemní. */
    public function effective(): ?WorkingWeek
    {
        return $this->own ?? $this->company;
    }
}
