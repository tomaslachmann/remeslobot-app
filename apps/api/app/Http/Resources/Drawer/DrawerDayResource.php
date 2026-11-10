<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Entry\RecentDay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Den na vstupu do šuplíku složený do jednoho řádku (CONTEXT: Složený den): datum, počet věcí
 * a řádek pro řemeslníka („Dnes · 11 věcí“ u dneška firmy, jinak „středa · 9 věcí“).
 *
 * TODO(#290): stejný tvar (`date`, `things`, `line`) má `previous_day` v `ConversationDayResource`;
 * až přihrádka Dny přidá výpis dnů, sjednotit na jeden sdílený resource složeného dne.
 *
 * @property RecentDay $resource
 */
final class DrawerDayResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{date: string, things: int, line: string} */
    public function toArray(Request $request): array
    {
        $day = $this->resource;

        return ['date' => (string) $day->date, 'things' => $day->things, 'line' => $day->line];
    }
}
