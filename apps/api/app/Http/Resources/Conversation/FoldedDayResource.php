<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\Days\FoldedDay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Den rozhovoru složený do jednoho řádku (CONTEXT: Složený den): datum, počet věcí a řádek pro
 * řemeslníka („Dnes · 11 věcí“ u dneška na vstupu do šuplíku, jinak „středa · 9 věcí“). Stejný tvar
 * má `previous_day` v rozhovoru i dny v šuplíku (vstup, výpis a detail dne).
 *
 * @property FoldedDay $resource
 */
final class FoldedDayResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{date: string, things: int, line: string} */
    public function toArray(Request $request): array
    {
        $day = $this->resource;

        return ['date' => (string) $day->date, 'things' => $day->things, 'line' => $day->line()];
    }
}
