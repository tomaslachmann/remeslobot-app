<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Sections\StepLog\StepLogPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stránka deníku přihrádky Co udělala Bára: kroky od nejnovějšího, počet všech kroků výběru (ne jen
 * na stránce) a kurzor další stránky (`null` = poslední stránka).
 *
 * @property StepLogPage $resource
 */
final class DrawerStepPageResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{items: AnonymousResourceCollection<int, DrawerStepResource>, count: int, next_cursor: string|null} */
    public function toArray(Request $request): array
    {
        $page = $this->resource;

        return [
            'items' => DrawerStepResource::collection($page->items),
            'count' => $page->count,
            'next_cursor' => $page->nextCursor,
        ];
    }
}
