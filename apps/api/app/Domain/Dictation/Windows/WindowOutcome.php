<?php

namespace App\Domain\Dictation\Windows;

/** Co se s oknem diktátu stalo; odpověď POST okna ho vrací vedle stavu slotů. */
enum WindowOutcome: string
{
    /** Model okno zpracoval a stabilizátor změnil blok. */
    case Processed = 'processed';

    /** Okno má `seq` nižší nebo stejné jako poslední přijaté: zahodilo se, blok je beze změny. */
    case Stale = 'stale';

    /**
     * Živost skončila (40 oken, 3 minuty nebo měkký strop útraty firmy): segmenty se uložily pro
     * finální průchod, model se nevolal.
     */
    case NotLive = 'not_live';

    /** Okno nepřineslo žádný nový segment: model se nevolal. */
    case Unchanged = 'unchanged';
}
