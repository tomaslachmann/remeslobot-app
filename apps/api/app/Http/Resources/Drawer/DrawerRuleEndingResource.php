<?php

namespace App\Http\Resources\Drawer;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Otázka před vypnutím dohody v přihrádce Dohody (#2538).
 *
 * @property string $resource
 */
final class DrawerRuleEndingResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{question: string} */
    public function toArray(Request $request): array
    {
        return ['question' => (string) $this->resource];
    }
}
