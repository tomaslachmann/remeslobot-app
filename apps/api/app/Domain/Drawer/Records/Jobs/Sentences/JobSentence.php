<?php

namespace App\Domain\Drawer\Records\Jobs\Sentences;

use App\Domain\Drawer\Records\Jobs\JobFacts;
use App\Support\Registry\Named;

/**
 * Věta stavu rozdělané zakázky (#949, návrh 11c): na kom nebo na čem zakázka stojí („Čeká na
 * Novákovou“, „Navrženo“). Není to stav zakázky. Server pošle stálé jméno věty, slova k němu má
 * aplikace (zakladatel 10. 11. 2026: „Klíč ze serveru“). Každá věta je modul ve vlastní
 * podsložce a registruje se v {@see JobSentences}.
 */
interface JobSentence extends Named
{
    /** Platí věta pro zakázku s těmito fakty? Rozhoduje jen z dat, nikdy z textu (ADR 0041). */
    public function applies(JobFacts $facts): bool;
}
