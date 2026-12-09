<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\QuickReplies;
use App\Http\OpenApi\Blocks\ConversationBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Záznam rozhovoru pro aplikaci. Co je v `text` a `block`, říká druh záznamu (`kind`): text
 * řemeslníka a parťáka má `text`, blok má `block`, místo karty návrhu v rozhovoru `proposal_id` a krok deníku
 * `step_id`; ostatní pole jsou null. Záznam, který místem karty není (říká to druh), `proposal_id` nemá. Blok má druh (`block.type`) a sloty podle druhu
 * (`block.slots`); tvar slotů každého druhu je schéma jeho modulu v `app/Domain/Conversation/Blocks`
 * a kontrakt ho popisuje sjednocením podle `type` (`ConversationBlock`).
 * `author` říká, kdo záznam psal. `seq` je pořadí v rozhovoru napříč dny (kurzor pro dočtení),
 * `date` den firmy, na který záznam patří. `turn_id` je tah parťáka, který záznam zapsal (stejné ID
 * nese stream `turn_event`, záznam nahradí jeho průběžný text); text řemeslníka ho nemá (null).
 * `thinking` je u odpovědi parťáka to, co si promýšlel před voláním nástrojů, a jak dlouho (#705);
 * tah bez nástroje, nebo když před nástrojem nic nenapsal, ho nemá (null). Tah končící jen bloky
 * bez závěrečného textu ho má u posledního bloku, doplněné po konci tahu: `entry_added` nese jen `seq`,
 * aplikace po něm dočte blok bez `thinking` po kurzoru `after_seq`, doplnění kurzor neposune a `thinking`
 * vrátí až nové načtení dne. Tah bez bloku i bez závěrečného textu ho nemá kam uložit.
 * `quick_replies` jsou rychlé odpovědi k odpovědi parťáka (#1816), jen u zprávy, po které nepřišla další; jinak pole v odpovědi není (záznam je má v obsahu dál).
 *
 * @property ConversationEntry $resource
 */
final class ConversationEntryResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, kind: string, author: 'tradesman'|'assistant', seq: int, date: string, created_at: string, text: string|null, block: array{type: string, slots: array<string, mixed>}|null, proposal_id: string|null, step_id: string|null, turn_id: string|null, thinking: array{text: string, duration_ms: int}|null, quick_replies: list<string>|MissingValue} */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $kind = self::kind($entry);
        $view = $kind->view($entry);
        $offered = QuickReplies::offered($entry, $view->quickReplies);

        return [
            'id' => $entry->id,
            'kind' => $entry->kind,
            'author' => $kind->author()->value,
            'seq' => $entry->seq,
            'date' => $entry->local_date,
            'created_at' => $entry->created_at->toIso8601ZuluString('microsecond'),
            'text' => $view->text,
            /** @var ConversationBlock|null */
            'block' => self::block($view),
            /** Návrh, jehož karta má v rozhovoru místo na tomto záznamu; `null`, když záznam místem karty není. */
            'proposal_id' => $view->placesProposal ? $entry->proposal_id : null,
            'step_id' => $entry->step_id,
            'turn_id' => $entry->turn_id,
            'thinking' => $view->thinking?->body(),
            /** Rychlé odpovědi pod touto zprávou Báry (#1816): 2 až 4 krátké věty v 1. osobě řemeslníka. Ťuknutí pošle text jako obyčejnou zprávu, nic neschvaluje. Pole je jen u zprávy, po které nepřišla další zpráva (řemeslníkova ani další odpověď Báry); jinak a u zprávy bez nich chybí. Nenahrazují psaní ani hlas. */
            'quick_replies' => $offered ?? new MissingValue,
        ];
    }

    /** @return array{type: string, slots: array<string, mixed>}|null */
    private static function block(EntryView $view): ?array
    {
        return $view->block === null ? null : ['type' => $view->block->type, 'slots' => $view->block->slots];
    }

    /** Modul druhu záznamu (typ návratu pomáhá odvodit tvar kontraktu). */
    private static function kind(ConversationEntry $entry): EntryKind
    {
        return app(EntryKinds::class)->stored($entry->kind);
    }
}
