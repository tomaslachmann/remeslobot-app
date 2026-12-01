<?php

namespace App\Domain\Assistant\Tools;

/**
 * Nástroj, kterým tah ruší obsazení nebo nepřítomnost řemeslníka. Jen tah, který takový nástroj má
 * ({@see TurnTools::forTurn()}), dostane u záznamů kalendáře, jestli jdou zrušit (`cancellable`); tah bez něj (Hlídač,
 * #1701) záznamy jen čte a pokyn ke zrušení nedostane.
 */
interface CancelsCalendarEntries extends TurnTool {}
