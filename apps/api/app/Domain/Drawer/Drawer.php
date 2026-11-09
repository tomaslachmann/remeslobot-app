<?php

namespace App\Domain\Drawer;

use App\Domain\Conversation\Conversation;
use App\Domain\Drawer\Entry\DrawerEntry;
use App\Domain\Drawer\Entry\RecentDay;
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
     * Den je řádek z počtu věcí, dnešek se jmenuje „Dnes“ (zakladatel k #287: „Zatím počet věcí“,
     * „Tři poslední dny s věcmi“). TODO(#290): věta dne od parťáka (návrh 10a, 11e).
     *
     * TODO(#290): dny se čtou po jednom přes `foldedBefore()` (dva dotazy na den); až přihrádka Dny
     * zavede výpis dnů, nahradit jedním dotazem `Conversation::recentFolded(int $limit)`.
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
            $days[] = RecentDay::of($day, $today);
            $before = $day->date;
        }

        return new DrawerEntry($today, $days, $this->sections->all());
    }
}
