<?php

namespace App\Http\Resources;

use App\Domain\Users\CompanyMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Firma přihlášeného uživatele s jeho rolí.
 *
 * @property CompanyMembership $resource
 */
final class CompanyMembershipResource extends JsonResource
{
    /** Bez obalu `data`, stejně jako ostatní odpovědi API. */
    public static $wrap = null;

    /** @return array{id: string, name: string, role: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->companyId,
            'name' => $this->resource->name,
            'role' => $this->resource->role->value,
        ];
    }
}
