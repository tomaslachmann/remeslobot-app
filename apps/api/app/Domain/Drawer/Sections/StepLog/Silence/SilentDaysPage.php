<?php

namespace App\Domain\Drawer\Sections\StepLog\Silence;

use App\Domain\Assistant\Thinking\ThinkingLog;
use App\Domain\People\Person;

/**
 * Stránka dnů, kdy Bára zvažovala (#197): dny od nejnovějšího ({@see ThinkingLog::days()}), u rozhodnutí, které má
 * zákazníka, jeho aktuální místnost a člověk (podle ID rozhodnutí), a kurzor další stránky, což je den, před kterým
 * výpis pokračuje (`null` = poslední stránka).
 *
 * @phpstan-import-type Day from ThinkingLog
 */
final readonly class SilentDaysPage
{
    /**
     * @param  list<Day>  $days
     * @param  array<string, array{room_id: string, customer: Person|null}>  $rooms
     */
    public function __construct(public array $days, public array $rooms, public ?string $nextCursor) {}
}
