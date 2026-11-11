<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Sections\StepLog\StepLogPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stránka deníku přihrádky Co udělala Bára: kroky od nejnovějšího, počet všech kroků výběru (ne jen
 * na stránce), kurzor další stránky (`null` = poslední stránka) a počty kroků po dnech.
 *
 * @property StepLogPage $resource
 */
final class DrawerStepPageResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{items: AnonymousResourceCollection<int, DrawerStepResource>, count: int, next_cursor: string|null, days: list<array{date: string, count: int}>} */
    public function toArray(Request $request): array
    {
        $page = $this->resource;

        return [
            'items' => DrawerStepResource::collection($page->items),
            'count' => $page->count,
            'next_cursor' => $page->nextCursor,
            /**
             * Každý den firmy, ve kterém je krok na stránce, od nejnovějšího (`date` jako `today` šuplíku):
             * kolik kroků výběru má za celý den, i na jiných stránkách („Dnes · 11 kroků“).
             *
             * @var list<array{date: string, count: int}>
             */
            'days' => array_map(fn (string $date, int $count) => ['date' => $date, 'count' => $count], array_keys($page->days), array_values($page->days)),
        ];
    }
}
