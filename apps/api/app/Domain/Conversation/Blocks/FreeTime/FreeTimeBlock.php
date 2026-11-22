<?php

namespace App\Domain\Conversation\Blocks\FreeTime;

use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\ScheduleSlots;

/**
 * Volno řemeslníka („Kdy mám volno?“): dny, na které se díval, celá volná okna z kalendáře
 * (`Availability`, #26) v pořadí začátku a zdroje, které kalendář ještě nezná (`unknown`: jména
 * soukromých zdrojů {@see CompanyCalendar::PRIVATE_SOURCES}, obsazeno a nepřítomnosti); okna jsou
 * volná jen podle toho, co kalendář zná. Okno nese, jakou část pracovního dne zabírá, a blok termíny
 * těch dnů (`appointments`), ať aplikace u okna řekne, co zbytek dne zabírá (#602).
 */
final readonly class FreeTimeBlock implements BlockType
{
    public const string NAME = 'free_time';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        return ScheduleSlots::withOptional(['from' => ScheduleSlots::DATE, 'to' => ScheduleSlots::DATE, 'windows' => ScheduleSlots::windows(),
            'unknown' => '{"type":"array","items":{"type":"string","enum":'.json_encode(array_keys(CompanyCalendar::PRIVATE_SOURCES), JSON_THROW_ON_ERROR).'}}'], ['appointments' => ScheduleSlots::calendarParts()]);
    }

    public function brief(array $slots): array
    {
        return ScheduleSlots::orderedBrief($slots, ['from', 'to', 'unknown'], 'windows');
    }
}
