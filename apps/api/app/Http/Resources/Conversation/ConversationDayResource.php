<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\ConversationPage;
use App\Domain\Drawer\Entry\RecentDay;
use App\Domain\Proposals\Proposal;
use App\Http\Resources\Drawer\DrawerDayResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jeden den rozhovoru (den je stránka): den firmy a jeho záznamy v pořadí rozhovoru. Nad ním
 * poslední dřívější den s věcmi složený do jednoho řádku (`previous_day.line`, „pátek · 5 věcí“;
 * `null`, když takový není) a u dneška jedna věta o tom, co se změnilo (`changes.sentence`; od
 * Minule, bez něj od začátku dneška, kdy `seen_seq` a `seen_on` jsou null; u jiného dne `null`).
 * `superseded_proposals` je stopa otázek, které ten den Bára nahradila novější (#693).
 *
 * @property ConversationPage $resource
 */
final class ConversationDayResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{date: string, entries: AnonymousResourceCollection<int, ConversationEntryResource>, previous_day: DrawerDayResource|null, changes: array{seen_seq: int|null, seen_on: string|null, things: int, waiting: int, sentence: string}|null, superseded_proposals: list<array{proposal_id: string, successor_id: string, superseded_at: string}>} */
    public function toArray(Request $request): array
    {
        $page = $this->resource;
        $previous = $page->previousDay;
        $changes = $page->changes;

        return [
            'date' => (string) $page->day->date,
            'entries' => ConversationEntryResource::collection($page->day->entries),
            // Dřívější den je vždy před stránkou, takže se nikdy nejmenuje „Dnes“; sdílený tvar dne má jedno místo (DrawerDayResource).
            'previous_day' => $previous === null ? null : new DrawerDayResource(RecentDay::of($previous, $page->day->date)),
            'changes' => $changes === null ? null : [
                'seen_seq' => $changes->seenSeq,
                'seen_on' => $changes->seenOn === null ? null : (string) $changes->seenOn,
                'things' => $changes->things,
                'waiting' => $changes->waiting,
                'sentence' => (string) $page->changeSentence,
            ],
            /**
             * Otázky, které ten den Bára nahradila novější, od nejstarší (CONTEXT: Nahrazení otázky). Každá položka je jedna stopa „staženo, nahrazeno novější otázkou“, v řetězu má stopu každý článek. `proposal_id` je nahrazená otázka, `successor_id` její přímý nástupce, `superseded_at` okamžik nahrazení (ISO 8601 v UTC). Den je den nahrazení, i když otázka vznikla dřív. Nahrazení nepřidává záznam a neposouvá `seq`. Prázdný seznam: ten den žádná otázka nahrazena nebyla. Omezení: aplikace listuje do minulosti přes `previous_day` a ten vede jen na dny s věcmi, den, kde byla jen stopa, tak odkazem dosažitelný není a stopa je v něm jen při čtení s `date`.
             *
             * @var list<array{proposal_id: string, successor_id: string, superseded_at: string}>
             */
            'superseded_proposals' => array_map(self::trace(...), $page->replacements),
        ];
    }

    /** @return array{proposal_id: string, successor_id: string, superseded_at: string} */
    private static function trace(Proposal $replacement): array
    {
        return [
            'proposal_id' => (string) $replacement->supersedes_id,
            'successor_id' => $replacement->id,
            'superseded_at' => $replacement->created_at?->toIso8601ZuluString() ?? '',
        ];
    }
}
