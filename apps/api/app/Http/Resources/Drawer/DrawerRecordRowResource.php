<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\RecordRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Řádek záznamu šuplíku, stejný pro každý druh: adresa, podle které jde záznam přečíst celý
 * (`druh/id`), to, podle čeho ho člověk pozná, čas záznamu a stav u druhu, jehož záznam stav má
 * (stav zakázky); slovo ke stavu má aplikace.
 *
 * @property RecordRow $resource
 */
final class DrawerRecordRowResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status: string|null} */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            'address' => $row->address->toString(),
            'kind' => $row->kind,
            'title' => $row->title,
            'subtitle' => $row->subtitle,
            'date' => $row->date?->toIso8601String(),
            'status' => $row->status,
        ];
    }
}
