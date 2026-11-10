<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\RecordPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stránka výpisu záznamů šuplíku: řádky, počet všech záznamů dotazu (ne jen na stránce) a kurzor
 * další stránky (`null` = poslední stránka).
 *
 * @property RecordPage $resource
 */
final class DrawerRecordPageResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{items: AnonymousResourceCollection<int, DrawerRecordRowResource>, count: int, next_cursor: string|null} */
    public function toArray(Request $request): array
    {
        $page = $this->resource;

        return [
            'items' => DrawerRecordRowResource::collection($page->toArray()['items']),
            'count' => $page->count,
            'next_cursor' => $page->nextCursor,
        ];
    }
}
