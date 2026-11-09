<?php

namespace App\Domain\Drawer;

use App\Domain\Conversation\Conversation;
use App\Domain\Drawer\Entry\DrawerEntry;
use App\Domain\Drawer\Sections\Sections;

/**
 * Šuplík řemeslníka (vize 5.7): místo, kam se dívá sám, bez ptaní. Tady je jeho vstup; obsah
 * přihrádek čtou jejich vlastní tickety (#288 až #295) a záznamy registr druhů ({@see Records\RecordKinds}).
 */
final readonly class Drawer
{
    /** Kolik posledních dnů vstup ukáže (návrh 10a kreslí tři). */
    private const int RECENT_DAYS = 3;

    public function __construct(
        private Conversation $conversation,
        private Sections $sections,
    ) {}

    /**
     * Vstup do šuplíku uživatele z kontextu: poslední dny, kdy v jeho rozhovoru byla nějaká věc
     * (prázdný den se přeskočí stejně jako nad dneškem v rozhovoru, #220), od nejnovějšího včetně
     * dneška, a přihrádky v pevném pořadí registru ({@see Sections}).
     *
     * TODO(#290): věta dne od parťáka (návrh 10a, 11e) ještě není, den je zatím řádek z počtu věcí.
     */
    public function entry(): DrawerEntry
    {
        $today = $this->conversation->today();
        $days = [];
        $before = $today->next();

        while (count($days) < self::RECENT_DAYS) {
            $day = $this->conversation->foldedBefore($before);
            if ($day === null) {
                break;
            }
            $days[] = $day;
            $before = $day->date;
        }

        return new DrawerEntry($today, $days, $this->sections->all());
    }
}
