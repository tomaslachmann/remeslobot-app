<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Sections\Section;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Přihrádka šuplíku (CONTEXT: Přihrádka): stálé jméno, podle kterého ji aplikace pozná.
 *
 * @property Section $resource
 */
final class DrawerSectionResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{name: string} */
    public function toArray(Request $request): array
    {
        return ['name' => $this->resource->name()];
    }
}
