<?php

namespace App\Http\Resources\BusinessRegister;

use App\Domain\BusinessRegister\Lookup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Výsledek hledání v registru. Stav `not_found`, `too_many` i `unavailable` je platná odpověď:
 * seznámení pokračuje přes IČO, novou živnost nebo údaje řečené ručně.
 *
 * @property Lookup $resource
 */
final class LookupResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{status: 'found'|'not_found'|'too_many'|'unavailable', total: int|null, matches: AnonymousResourceCollection<int, RegisteredBusinessResource>} */
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->resource->status->value,
            'total' => $this->resource->total,
            'matches' => RegisteredBusinessResource::collection($this->resource->matches),
        ];
    }
}
