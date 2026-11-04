<?php

namespace Tests\Support\Appointments;

use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Support\Time\TimeRange;

/**
 * Obsazené časy (#79) a nepřítomnosti (#80) v testu termínů: zatím žádné. Termíny dodává
 * skutečný zdroj modulu termínů.
 */
final readonly class EmptyCalendarSources implements AbsenceSource, BusyTimeSource
{
    public static function bind(): void
    {
        app()->bind(BusyTimeSource::class, self::class);
        app()->bind(AbsenceSource::class, self::class);
    }

    public function forMembership(string $membershipId, TimeRange $range): array
    {
        return [];
    }
}
