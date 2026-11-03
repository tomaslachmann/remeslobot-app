<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\ConversationDay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jeden den rozhovoru (den je stránka): den firmy a jeho záznamy v pořadí rozhovoru.
 *
 * @property ConversationDay $resource
 */
final class ConversationDayResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{date: string, entries: AnonymousResourceCollection<int, ConversationEntryResource>} */
    public function toArray(Request $request): array
    {
        return [
            'date' => (string) $this->resource->date,
            'entries' => ConversationEntryResource::collection($this->resource->entries),
        ];
    }
}
