<?php

namespace App\Domain\Assistant\Tools;

/**
 * Značka nástroje, který modelu vydává obsazení a nepřítomnosti řemeslníka (výpis záznamů, rozvrh dne, týdne
 * a měsíce; #1692, #1701). Čtení záznamů si ji bere typem (`ScheduleEntries::reader()`,
 * `ListCalendarEntriesTool::entriesIn()`), takže nástroj bez značky je nevydá. Na straně zákazníka (zákazník,
 * telefon) takový nástroj být nesmí: hlídá `CalendarEntriesToolsTest`.
 */
interface ReadsCalendarEntries extends TurnTool {}
