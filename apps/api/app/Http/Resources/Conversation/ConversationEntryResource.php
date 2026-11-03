<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\EntryView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Záznam rozhovoru pro aplikaci. Co je v `text` a `block`, říká druh záznamu (`kind`): text
 * řemeslníka a parťáka má `text`, blok má `block`, odkaz na návrh `proposal_id` a na krok deníku
 * `step_id`; ostatní pole jsou null. `author` říká, kdo záznam psal. `seq` je pořadí v rozhovoru
 * napříč dny (kurzor pro dočtení), `date` den firmy, na který záznam patří.
 *
 * @property ConversationEntry $resource
 */
final class ConversationEntryResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, kind: string, author: 'tradesman'|'assistant', seq: int, date: string, created_at: string, text: string|null, block: array{type: string}|null, proposal_id: string|null, step_id: string|null} */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $kind = self::kind($entry);
        $view = $kind->view($entry);

        return [
            'id' => $entry->id,
            'kind' => $entry->kind,
            'author' => $kind->author()->value,
            'seq' => $entry->seq,
            'date' => $entry->local_date,
            'created_at' => $entry->created_at->toIso8601ZuluString('microsecond'),
            'text' => $view->text,
            'block' => self::block($view),
            'proposal_id' => $entry->proposal_id,
            'step_id' => $entry->step_id,
        ];
    }

    /** @return array{type: string}|null */
    private static function block(EntryView $view): ?array
    {
        $type = $view->blockType;

        // Přetypování říká odvození kontraktu, že `type` v bloku null není.
        return $type === null ? null : ['type' => (string) $type];
    }

    /** Modul druhu záznamu (typ návratu pomáhá odvodit tvar kontraktu). */
    private static function kind(ConversationEntry $entry): EntryKind
    {
        return app(EntryKinds::class)->stored($entry->kind);
    }
}
