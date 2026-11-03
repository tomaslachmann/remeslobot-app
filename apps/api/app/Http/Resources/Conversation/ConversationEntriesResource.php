<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\EntriesAfter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Záznamy rozhovoru po kurzoru, od nejstaršího. Když jich je `limit`, další čtení pokračuje
 * po `seq` posledního.
 *
 * @property EntriesAfter $resource
 */
final class ConversationEntriesResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{entries: AnonymousResourceCollection<int, ConversationEntryResource>} */
    public function toArray(Request $request): array
    {
        return ['entries' => ConversationEntryResource::collection($this->resource->entries)];
    }
}
