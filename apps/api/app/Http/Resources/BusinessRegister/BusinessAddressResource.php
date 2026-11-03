<?php

namespace App\Http\Resources\BusinessRegister;

use App\Domain\BusinessRegister\BusinessAddress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sídlo po částech; část, kterou registr ani řemeslník nedodal, je null.
 *
 * @property BusinessAddress $resource
 */
final class BusinessAddressResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null} */
    public function toArray(Request $request): array
    {
        return [
            'street' => $this->resource->street,
            'building_number' => $this->resource->buildingNumber,
            'city' => $this->resource->city,
            'postal_code' => $this->resource->postalCode,
            'country' => $this->resource->country,
        ];
    }
}
