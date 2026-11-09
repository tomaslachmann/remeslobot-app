<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Entry\DrawerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vstup do šuplíku: dnešek firmy, poslední dny s věcmi od nejnovějšího a přihrádky v pevném pořadí.
 *
 * @property DrawerEntry $resource
 */
final class DrawerResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{today: string, recent_days: AnonymousResourceCollection<int, DrawerDayResource>, sections: AnonymousResourceCollection<int, DrawerSectionResource>} */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;

        return [
            'today' => (string) $entry->today,
            'recent_days' => DrawerDayResource::collection($entry->recentDays),
            'sections' => DrawerSectionResource::collection($entry->sections),
        ];
    }
}
