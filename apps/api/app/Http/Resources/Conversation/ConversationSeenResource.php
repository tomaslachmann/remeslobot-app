<?php

namespace App\Http\Resources\Conversation;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Platné Minule po zápisu: `seq` posledního viděného záznamu. Když aplikace poslala starší `seq`,
 * je tu to novější, které už platilo.
 *
 * @property int $resource
 */
final class ConversationSeenResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{seen_seq: int} */
    public function toArray(Request $request): array
    {
        // Přetypování říká odvození kontraktu, že je to celé číslo.
        return ['seen_seq' => (int) $this->resource];
    }
}
