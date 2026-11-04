<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\ConversationPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jeden den rozhovoru (den je stránka): den firmy a jeho záznamy v pořadí rozhovoru. Nad ním
 * předchozí den složený do jednoho řádku (`previous_day.line`, „středa · 9 věcí“; `null`, když
 * v něm žádná věc nebyla) a u dneška jedna věta o tom, co se změnilo od Minule
 * (`changes.sentence`; `null` u jiného dne a dokud aplikace Minule nikdy neposunula).
 *
 * @property ConversationPage $resource
 */
final class ConversationDayResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{date: string, entries: AnonymousResourceCollection<int, ConversationEntryResource>, previous_day: array{date: string, things: int, line: string}|null, changes: array{seen_seq: int, seen_on: string, things: int, waiting: int, sentence: string}|null} */
    public function toArray(Request $request): array
    {
        $page = $this->resource;
        $previous = $page->previousDay;
        $changes = $page->changes;

        return [
            'date' => (string) $page->day->date,
            'entries' => ConversationEntryResource::collection($page->day->entries),
            'previous_day' => $previous === null ? null : ['date' => (string) $previous->date, 'things' => $previous->things, 'line' => $previous->line()],
            'changes' => $changes === null ? null : [
                'seen_seq' => $changes->seenSeq,
                'seen_on' => (string) $changes->seenOn,
                'things' => $changes->things,
                'waiting' => $changes->waiting,
                'sentence' => (string) $page->changeSentence,
            ],
        ];
    }
}
