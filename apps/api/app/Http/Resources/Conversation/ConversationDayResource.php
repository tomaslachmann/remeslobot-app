<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\ConversationPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jeden den rozhovoru (den je stránka): den firmy a jeho záznamy v pořadí rozhovoru. Nad ním
 * poslední dřívější den s věcmi složený do jednoho řádku (`previous_day.line`, „pátek · 5 věcí“;
 * `null`, když takový není) a u dneška jedna věta o tom, co se změnilo (`changes.sentence`; od
 * Minule, bez něj od začátku dneška, kdy `seen_seq` a `seen_on` jsou null; u jiného dne `null`).
 *
 * @property ConversationPage $resource
 */
final class ConversationDayResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{date: string, entries: AnonymousResourceCollection<int, ConversationEntryResource>, previous_day: array{date: string, things: int, line: string}|null, changes: array{seen_seq: int|null, seen_on: string|null, things: int, waiting: int, sentence: string}|null} */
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
                'seen_on' => $changes->seenOn === null ? null : (string) $changes->seenOn,
                'things' => $changes->things,
                'waiting' => $changes->waiting,
                'sentence' => (string) $page->changeSentence,
            ],
        ];
    }
}
