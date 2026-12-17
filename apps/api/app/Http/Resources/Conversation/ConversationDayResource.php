<?php

namespace App\Http\Resources\Conversation;

use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Conversation\ConversationPage;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\IssuesDocumentType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Http\OpenApi\Json\JsonObject;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jeden den rozhovoru (den je stránka): den firmy a jeho záznamy v pořadí rozhovoru. Nad ním
 * poslední dřívější den s věcmi složený do jednoho řádku (`previous_day.line`, „pátek · 5 věcí“;
 * `null`, když takový není) a u dneška jedna věta o tom, co se změnilo (`changes.sentence`; od
 * Minule, bez něj od začátku dneška, kdy `seen_seq` a `seen_on` jsou null; u jiného dne `null`).
 * `superseded_proposals` je stopa otázek, které ten den Bára nahradila novější (#693); `decided_proposals` stopa karet, které ten den vyřídil on (#1811).
 *
 * @property ConversationPage $resource
 */
final class ConversationDayResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{date: string, entries: AnonymousResourceCollection<int, ConversationEntryResource>, previous_day: FoldedDayResource|null, changes: array{seen_seq: int|null, seen_on: string|null, things: int, waiting: int, sentence: string}|null, superseded_proposals: list<array{proposal_id: string, successor_id: string, superseded_at: string}>, decided_proposals: list<array{proposal_id: string, answer: array<string, mixed>, answered_via: string, outcome: SettlementOutcome|null, document_id: string|null, document_kind: string|null, document_number: string|null}>, absence: array{id: string, first_day: string, return_date: string}|null} */
    public function toArray(Request $request): array
    {
        $page = $this->resource;
        $previous = $page->previousDay;
        $changes = $page->changes;

        return [
            'date' => (string) $page->day->date,
            'entries' => ConversationEntryResource::collection($page->day->entries),
            'previous_day' => $previous === null ? null : new FoldedDayResource($previous),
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
            /**
             * Karty, které ten den vyřídil on sám a které proto z výpisu otevřených karet zmizely, od nejstarší: z nich aplikace složí stopu „Tvoje odpověď: …“ stejnou, jakou ukáže po ťuknutí. `answer` je jeho odpověď tak, jak ji karta nabízela v `answer_options` (u vlastních slov `{"text": …}`; bez jeho zpráv a slov z rozhovoru a bez značek systému), `answered_via` kudy přišla: `card` (ťuknutím nebo slovy do karty), `conversation` (Bára ji zapsala podle jeho věty) nebo `agreement` (podle dohody o samostatnosti odpověděla Bára sama, on ne). `outcome` je, jak karta dopadla; `null`, dokud provedení běží na pozadí. `document_id` je doklad (faktura, dobropis), který schválení opravdu vystavilo (#1508): aplikace pod stopou nabídne jeho PDF; `null` u karty, která doklad nevystavuje, i u neprovedené (`failed`) a ještě neprovedené. `document_kind` a `document_number` říkají, co to je (`Faktura`, `2026000018`), ať jde dva doklady v rozhovoru rozlišit; `null` i u `document_id: null`. Karta vyřízená kolegou nebo stažená tu není. Prázdný seznam: ten den žádnou kartu nevyřídil.
             *
             * @var list<array{proposal_id: string, answer: JsonObject, answered_via: string, outcome: SettlementOutcome|null, document_id: string|null, document_kind: string|null, document_number: string|null}>
             */
            'decided_proposals' => array_map(self::decision(...), $page->decided),
            /**
             * Nepřítomnost, která dnes (v pásmu firmy) trvá u toho, kdo rozhovor čte: `first_day` je první den, `return_date` den návratu (první den po nepřítomnosti; při překrývajících se a navazujících nepřítomnostech ten nejpozdější), `id` její ID. `null`, když dnes nic takového nemá: žádná, začíná až zítra, je ukončená, nebo je cizí (kolegova se sem nedostane). Bez důvodu. Platí k dnešku firmy, i když se čte starší den s `date`.
             *
             * @var array{id: string, first_day: string, return_date: string}|null
             */
            'absence' => $page->absence,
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

    /** @return array{proposal_id: string, answer: array<string, mixed>, answered_via: string, outcome: SettlementOutcome|null, document_id: string|null, document_kind: string|null, document_number: string|null} */
    private static function decision(Proposal $proposal): array
    {
        $answer = $proposal->answer ?? [];
        $type = app(ProposalTypes::class)->find($proposal->type);
        $documentId = $type instanceof IssuesDocumentType ? $type->issuedDocument($proposal) : null;
        $document = $documentId === null ? null : Document::query()->find($documentId);

        return [
            'proposal_id' => $proposal->id,
            'answer' => Answer::given($answer),
            'answered_via' => CardOutcomes::via($answer),
            'outcome' => $proposal->outcome,
            'document_id' => $documentId,
            // Jméno dokladu je titul tisku bez daňového dovětku (typ dokladu, ADR 0039), číslo jako na dokladu (ADR 0048).
            'document_kind' => $document === null ? null : app(DocumentTypes::class)->get($document->doc_type)->printedTitle(false),
            'document_number' => $document === null ? null : IssuedPayment::numberOf($document),
        ];
    }
}
