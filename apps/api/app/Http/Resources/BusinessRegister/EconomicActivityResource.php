<?php

namespace App\Http\Resources\BusinessRegister;

use App\Domain\BusinessRegister\EconomicActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property EconomicActivity $resource */
final class EconomicActivityResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{code: string, name: string|null} */
    public function toArray(Request $request): array
    {
        return $this->resource->toArray();
    }
}
