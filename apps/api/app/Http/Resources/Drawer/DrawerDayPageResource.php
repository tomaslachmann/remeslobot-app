<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Sections\Days\DayPage;
use App\Http\Resources\Conversation\FoldedDayResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stránka výpisu dnů přihrádky Dny: dny s věcmi od nejnovějšího, počet všech takových dnů (ne jen
 * na stránce) a kurzor další stránky (`null` = poslední stránka).
 *
 * @property DayPage $resource
 */
final class DrawerDayPageResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{items: AnonymousResourceCollection<int, FoldedDayResource>, count: int, next_cursor: string|null} */
    public function toArray(Request $request): array
    {
        $page = $this->resource;

        return [
            'items' => FoldedDayResource::collection($page->items),
            'count' => $page->count,
            'next_cursor' => $page->nextCursor,
        ];
    }
}
