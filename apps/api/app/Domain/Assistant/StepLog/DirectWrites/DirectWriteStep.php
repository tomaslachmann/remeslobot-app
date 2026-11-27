<?php

namespace App\Domain\Assistant\StepLog\DirectWrites;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Steps\StepChange;
use App\Support\Registry\Named;

/**
 * Krok „udělal“ v deníku za přímý zápis nástroje (#1606): zápis, který nástroj provede rovnou, bez karty a bez
 * zprávy zákazníkovi (obsazeno, nepřítomnost, zrušení záznamu v kalendáři; další: náklad, kontakt, stav zakázky,
 * zápisník). Každý nástroj má jeden modul ve vlastní podsložce a jméno modulu je jméno nástroje; jádro
 * ({@see RecordDirectWrite}) modul jen najde v {@see DirectWriteSteps} a podle druhu zápisu se nevětví.
 *
 * Modul vidí jen výsledek příkazu (`Result::$data`) a tah, ne vstup volání: akce tedy musí ve výsledku vracet, co krok
 * potřebuje (id záznamu, čas…); u času je to {@see PeriodStep}. Modul z výsledku příkazu poskládá výsledek kroku: `change` ({@see StepChange}) a stálé hodnoty, ze kterých aplikace
 * pojmenuje řádek deníku (třeba `period`). Bez slov řemeslníka ani zákazníka: důvod obsazení se nikde neukládá.
 */
interface DirectWriteStep extends Named
{
    /**
     * Výsledek kroku za provedený příkaz `$result` v tahu `$turn`, nebo `null`, když příkaz nic nezměnil (už zrušený
     * záznam, vnější kalendář) a krok vznikat nemá.
     *
     * @return array<string, mixed>|null
     */
    public function result(Result $result, AssistantTurn $turn): ?array;
}
