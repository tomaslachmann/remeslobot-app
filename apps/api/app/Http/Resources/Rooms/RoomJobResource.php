<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Jobs\Job;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Zakázka, na kterou jde historii místnosti zúžit: ID pro filtr a název pro volbu.
 *
 * @property Job $resource
 */
final class RoomJobResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, title: string} */
    public function toArray(Request $request): array
    {
        return ['id' => $this->resource->id, 'title' => $this->resource->title];
    }
}
