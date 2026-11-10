<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Entry\SectionTile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Přihrádka šuplíku (CONTEXT: Přihrádka): stálé jméno, podle kterého ji aplikace pozná, a stálý
 * údaj na dlaždici (`count`), jen když ho přihrádka nese.
 *
 * @property SectionTile $resource
 */
final class DrawerSectionResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{name: string, count: MissingValue|int} */
    public function toArray(Request $request): array
    {
        $tile = $this->resource;

        return ['name' => $tile->name, 'count' => $tile->count ?? new MissingValue];
    }
}
