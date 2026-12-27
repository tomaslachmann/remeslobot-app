<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Conversation\Speech\SpokenReply;
use App\Http\OpenApi\Blocks\ConversationBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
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
 * `quick_replies` jsou možnosti otázky na konci odpovědi parťáka (#1816), jen u zprávy, po které nepřišla další; jinak pole
 * v odpovědi není (záznam je má v obsahu dál). Stránka záznamů to zjistí jedním dotazem ({@see newCollection()}).
 *
 * @property ConversationEntry $resource
 */
final class ConversationEntryResource extends JsonResource
{
    public static $wrap = null;

    /** Poslední záznam, po kterém rychlé odpovědi mizí ({@see QuickReplies::lastSeqs()}), když ho zjistila stránka. */
    private ?int $lastSeq = null;

    /** @var array{voiced: bool, blocked: string|null}|null Čtení nahlas ve firmě ({@see speechIn()}), když ho zjistila stránka. */
    private ?array $speech = null;

    /** @return array{id: string, kind: string, author: 'tradesman'|'assistant', seq: int, date: string, created_at: string, text: string|null, block: array{type: string, slots: array<string, mixed>}|null, proposal_id: string|null, step_id: string|null, turn_id: string|null, thinking: array{text: string, duration_ms: int}|null, quick_replies: list<string>|MissingValue, read_aloud: bool|MissingValue, read_aloud_blocked: string|MissingValue} */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $kind = self::kind($entry);
        $view = $kind->view($entry);
        $offered = $view->quickReplies === null ? null
            : QuickReplies::offered($entry, $view->quickReplies, $this->lastSeq ?? QuickReplies::lastSeqs([$entry->user_id])[$entry->user_id] ?? 0);

        $blocked = $this->readAloudBlocked();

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
            /** Rychlé odpovědi pod touto zprávou Báry (#1816): možnosti otázky na jejím konci, 2 až 4 krátké věty v 1. osobě řemeslníka. Ťuknutí pošle text jako obyčejnou zprávu, nic neschvaluje. Pole je jen u zprávy, po které nepřišla další zpráva (řemeslníkova ani další odpověď Báry); jinak a u zprávy bez nich chybí. Nenahrazují psaní ani hlas. */
            'quick_replies' => $offered ?? new MissingValue,
            /** Odpověď parťáka jde přečíst nahlas (#2446): aplikace u ní nabídne tlačítko. Pole je jen tam, kde to jde; jinak chybí. */
            'read_aloud' => $this->readAloud() ?: new MissingValue,
            /** Proč čtení nahlas teď nejde (#2471), věta pro řemeslníka: aplikace tlačítko zablokuje a větu u něj ukáže. Platí pro celou firmu v okamžiku odpovědi, takže rozhoduje nejnovější záznam, který aplikace má. Pole je jen vedle `read_aloud`, a jen když číst nejde (úsporný režim firmy, i na tvrdém stropu útraty); jinak chybí. */
            'read_aloud_blocked' => $blocked ?? new MissingValue,
        ];
    }

    /**
     * Stránka záznamů zjistí, po kterém záznamu rychlé odpovědi mizí, jedním dotazem pro všechny (review #1869 S2), ne
     * dotazem na každý záznam; jen když některý záznam nějaké nese. Stejně tak hlas parťáka a úsporný režim pro čtení nahlas (#2446, #2475).
     *
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): AnonymousResourceCollection
    {
        $collection = new AnonymousResourceCollection($resource, self::class);
        /** @var list<self> $items */
        $items = $collection->collection?->all() ?? [];
        $offering = array_filter($items, fn (self $item) => array_key_exists(QuickReplies::FIELD, $item->resource->body));
        $users = array_values(array_unique(array_map(fn (self $item) => (string) $item->resource->user_id, $offering)));

        if ($users !== []) {
            $last = QuickReplies::lastSeqs($users);
            foreach ($items as $item) {
                $item->lastSeq = $last[$item->resource->user_id] ?? 0;
            }
        }

        $spoken = array_filter($items, fn (self $item) => SpokenReply::textOf($item->resource) !== null);
        if ($spoken !== []) {
            $speech = self::speechIn(reset($spoken)->resource->company_id);
            foreach ($spoken as $item) {
                $item->speech = $speech;
            }
        }

        return $collection;
    }

    private function readAloud(): bool
    {
        return $this->speech()['voiced'];
    }

    private function readAloudBlocked(): ?string
    {
        return $this->speech()['blocked'];
    }

    /** @return array{voiced: bool, blocked: string|null} čtení tohoto záznamu: {@see speechIn()}, záznam bez textu ke čtení se nečte */
    private function speech(): array
    {
        return $this->speech ??= SpokenReply::textOf($this->resource) === null ? ['voiced' => false, 'blocked' => null] : self::speechIn($this->resource->company_id);
    }

    /** @return array{voiced: bool, blocked: string|null} má parťák firmy hlas a proč teď číst nesmí */
    private static function speechIn(string $companyId): array
    {
        $voiced = SpokenReply::voiceOf($companyId) !== null;

        return ['voiced' => $voiced, 'blocked' => $voiced ? SpokenReply::blockedFor($companyId) : null];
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
