<?php

namespace App\Domain\Assistant\Modes\Customer\ToolMemory;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Rooms\ReturnedAssignment;
use App\Domain\Rooms\Room;
use Carbon\CarbonImmutable;

/**
 * Paměť nástrojů v rozhovoru se zákazníkem (#1662, rodič #1492). Rozhodnutí zakladatele 27. 11. 2026: „Ano, s menším
 * stropem (Doporučeno)“, jen z téhož rozhovoru s týmž zákazníkem, poslední 4 zprávy; nic z rozhovoru řemeslníka ani
 * jiných zákazníků. Režim, rozhovor a zákazníka tahu hlídá jádro ({@see ToolMemory}).
 *
 * Hranice místnosti ({@see since()}):
 * - Vrácení přiřazení: cílová místnost měla v tazích během přiřazení zprávy cizího pisatele pod svým zákazníkem, filtr
 *   člověka je neodliší. Proto se z doby před vrácením nepřehraje nic, ani vlastní paměť cílového zákazníka z doby
 *   před přiřazením.
 * - Přiřazení jinam (`assigned_at`) je jen druhá pojistka: záznamy tahů zdrojové místnosti z doby přiřazení mají
 *   člověka cíle a vyřadí je už filtr člověka. Cena: anonymní místnost po vrácení zapomene i svou paměť z doby před
 *   přiřazením; raději méně paměti.
 * Místnost sloučeného člověka i přiřazená místnost se přesměruje, tahy dál běží nad cílem a záznamy původní místnosti
 * mají jiný subjekt, takže se nezahrnou.
 */
final class CustomerToolMemory
{
    /** 4 zprávy, nejvýš 72 hodin; blok do 6 000 znaků (asi 2 000 tokenů), jeden výsledek do 3 000 (stropy podle měření #1715: týden oken s dojezdem má kolem 2 000 znaků). */
    public static function policy(): ToolMemoryPolicy
    {
        return new ToolMemoryPolicy(turns: 4, maxAgeHours: 72, totalChars: 6000, resultChars: 3000);
    }

    /**
     * Pozdější z chvíle, kdy se místnost tahu přiřadila jinam, a z vrácení přiřazení do ní (s rezervou tahu, který
     * vrácení předběhl, #692); `null`, když se nic z toho nestalo. Čte ve firmě tahu z `CompanyContext::run()` volajícího.
     */
    public static function since(AssistantTurn $turn): ?CarbonImmutable
    {
        $room = Room::query()->whereKey($turn->subjectId)->first(['assigned_at', 'assignment_returned_at']);
        $changes = array_filter([
            $room?->assigned_at === null ? null : CarbonImmutable::parse($room->assigned_at),
            $room?->assignment_returned_at === null ? null : ReturnedAssignment::latestOvertaken(CarbonImmutable::parse($room->assignment_returned_at)),
        ]);

        return $changes === [] ? null : max($changes);
    }
}
