<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Calendar;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;
use RuntimeException;

/**
 * `fixtures.calendar`: pracovní doba firmy a délka zaměření (`SetCalendarSettings`). Pracovní
 * doba platí všech sedm dní, aby případ s relativními daty („zítra“) nezávisel na dni běhu.
 *
 * ```yaml
 * calendar: {hours: ['08:00', '16:00'], survey_minutes: 60}
 * ```
 */
final readonly class CalendarFixture implements Fixture
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'calendar';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $calendar = Shape::map($config, 'fixtures.calendar', ['hours', 'survey_minutes']);
        $hours = Shape::strings($calendar['hours'] ?? null, 'fixtures.calendar.hours');
        $minutes = Shape::int($calendar['survey_minutes'] ?? null, 'fixtures.calendar.survey_minutes', 1, 60) ?? 60;
        $week = array_fill_keys(range(1, 7), [$hours]);

        return function (TurnWorld $world) use ($week, $minutes): void {
            $result = $this->actions->run(Actor::system($world->companyId), new SetCalendarSettings($week, $minutes, null));

            if (! $result->ok()) {
                throw new RuntimeException("Kalendář z `fixtures.calendar` nešlo nastavit: {$result->reason}");
            }
        };
    }
}
