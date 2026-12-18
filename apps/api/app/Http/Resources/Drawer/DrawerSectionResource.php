<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Entry\SectionTile;
use App\Domain\Drawer\Sections\Money\MoneySection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Přihrádka šuplíku (CONTEXT: Přihrádka): stálé jméno, podle kterého ji aplikace pozná, a stálý
 * údaj na dlaždici (`count`), jen když ho přihrádka nese, a údaje navíc (`figures`), jen u přihrádky, která víc než
 * počet na dlaždici má (u `money` `owed` v haléřích a `overdue_count`, {@see MoneySection}).
 *
 * @property SectionTile $resource
 */
final class DrawerSectionResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{name: string, count: MissingValue|int, figures: MissingValue|array<string, int>} */
    public function toArray(Request $request): array
    {
        $tile = $this->resource;

        return ['name' => $tile->name, 'count' => $tile->count ?? new MissingValue, 'figures' => $tile->figures === [] ? new MissingValue : $tile->figures];
    }
}
