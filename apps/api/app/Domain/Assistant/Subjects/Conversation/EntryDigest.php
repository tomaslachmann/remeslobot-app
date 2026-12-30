<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryFacts;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\OutsideHistory;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Text\Shortened;

/**
 * Záznam rozhovoru a návrh jako data pro model (tah nad rozhovorem, věta o změnách #461): kdo,
 * kdy a co. Co záznam obsahuje, říká modul druhu ({@see EntryKinds}); tady se podle druhu nevětví.
 * Odpovědi na karty u záznamů skládá {@see CardAnswers}.
 */
final readonly class EntryDigest
{
    /** Kolik znaků věty před nástrojem nese historie (moje volba, #806). */
    private const int THINKING_LENGTH = 200;

    public function __construct(private EntryKinds $kinds, private CardAnswers $answers, private CardOutcomes $outcomes, private BlockTypes $blocks, private ProposalTypes $types) {}

    /**
     * Záznamy historie tahu: text, nebo výtah bloku ({@see BlockTypes::brief()}, #806), s větou, kterou
     * Bára napsala před nástrojem, a s tlačítky pod odpovědí (otázka v odpovědi je jen tady, paměť nástrojů ji nenese, #1717); návrh odkazem, krok s tím, co Bára udělala ({@see EntryFacts}). Řemeslníkova odpověď na otázku nese její
     * znění (#703), ať si parťák pamatuje, na co se ptal. Odkaz na vyřízenou kartu nese, jak dopadla
     * ({@see CardOutcomes}, #805). S `$citable` nese zpráva řemeslníka i své `id`, aby se o ni mohla opřít nabídka
     * dohody z opakovaného pokynu (`propose_rule`, #433); jinde (poznámky ze starší části rozhovoru) ID nepotřebují. Výsledek karty od systému, který
     * je jeho odpovědí na kartě (`said_on_card`, {@see CardAnswers::answers()}, #1828), nese pak jako jeho zpráva text,
     * `id` i znění otázky.
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function briefs(array $entries, string $timezone, bool $citable = false): array
    {
        $tradesman = $citable ? $this->kinds->writtenBy(EntryAuthor::Tradesman) : [];
        $proposals = $this->answers->referenced($entries);
        $answers = $this->answers->of(array_filter($entries, fn (ConversationEntry $entry) => $this->kinds->stored($entry->kind)->author() === EntryAuthor::Tradesman), $proposals)
            + ($citable ? $this->saidOnCard($entries, $proposals) : []);
        [$carriers, $answered] = $this->outcomePlaces($entries, $answers);
        $outcomes = self::replacedOnce($this->outcomes->of($proposals, $answered), $carriers);
        $facts = $this->facts($entries);

        return array_map(function (ConversationEntry $entry) use ($answers, $outcomes, $facts, $timezone, $tradesman, $carriers): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $answer = $answers[$entry->id] ?? null;
            $question = $answer['in_reply_to'] ?? null;
            $proposalId = $question === null ? $entry->proposal_id : null;
            $card = $entry->proposal_id ?? '';
            $outcome = ($carriers[$card] ?? null) === $entry->id ? $outcomes[$card] ?? null : null;

            $saidOnCard = $answer['said_on_card'] ?? null;

            return $this->said($entry, $timezone, [
                'id' => in_array($entry->kind, $tradesman, true) || $saidOnCard !== null ? $entry->id : null,
                'thinking' => $view->thinking === null ? null : Shortened::to($view->thinking->text, self::THINKING_LENGTH),
                'text' => $view->text ?? $saidOnCard,
                QuickReplies::FIELD => $view->quickReplies,
                'block' => $view->block === null ? null : $this->blocks->brief($view->block)->body(),
                'in_reply_to' => $question,
                'from' => $answer['from'] ?? null,
                'proposal_id' => $proposalId,
                'outcome' => $outcome,
                ...($facts[$entry->id] ?? []),
            ]);
        }, $entries);
    }

    /**
     * Historie tahu: záznamy rozhovoru ({@see briefs()}, s `id` jeho zpráv) a zvlášť fakta záznamů o tom, co se stalo
     * mimo rozhovor ({@see apart()}).
     *
     * @param  list<ConversationEntry>  $entries
     * @return array{0: list<array<string, mixed>>, 1: array<string, list<mixed>>}
     */
    public function history(array $entries, string $timezone): array
    {
        [$said, $lists] = $this->apart($entries);

        return [$this->briefs($said, $timezone, citable: true), $lists];
    }

    /**
     * Jedno dělení pro tah i shrnutí: záznamy rozhovoru a zvlášť fakta záznamů o tom, co se stalo mimo rozhovor
     * ({@see OutsideHistory}), v seznamech pod svým klíčem od nejstaršího. Záznam bez faktů v nich chybí.
     *
     * Kde úkon leží vůči záznamům historie, fakta neříkají, model má jen časy: údaj, který úkon váže na záznam historie
     * (čas posledního záznamu před ním, i jen Bářina), jí úkon v přehrání znovu připsal (review #2241 S1, ADR 0049).
     * Čeho se úkon týká, jde proto ke vstupu tahu ({@see affected()}).
     *
     * @param  list<ConversationEntry>  $entries
     * @return array{0: list<ConversationEntry>, 1: array<string, list<mixed>>}
     */
    public function apart(array $entries): array
    {
        $outside = $this->kinds->outsideHistory();
        $apart = array_values(array_filter($entries, fn (ConversationEntry $entry) => in_array($entry->kind, $outside, true)));
        $said = array_values(array_filter($entries, fn (ConversationEntry $entry) => ! in_array($entry->kind, $outside, true)));

        $lists = [];
        $facts = $this->facts($apart);
        foreach ($apart as $entry) {
            foreach ($facts[$entry->id] ?? [] as $key => $value) {
                $lists[$key][] = $value;
            }
        }

        return [$said, $lists];
    }

    /**
     * Čeho se týká, co se stalo mimo rozhovor ({@see OutsideHistory::AFFECTS}): za každý seznam z {@see apart()} sjednocení
     * přes jeho položky, bez opakování a v pořadí položek, pod klíčem seznamu s {@see OutsideHistory::AFFECTS_SUFFIX}.
     * Seznam, jehož položky nic takového neříkají, ve výsledku chybí. Jde ke vstupu tahu, ne k záznamům historie: údaj,
     * který úkon váže na Bářin záznam, jí úkon připsal a starší větu neopravil (přehrání #2241, kola 2 a 3).
     *
     * @param  array<string, list<mixed>>  $lists
     * @return array<string, array<string, list<mixed>>>
     */
    public static function affected(array $lists): array
    {
        $affected = [];
        foreach ($lists as $key => $items) {
            foreach ($items as $item) {
                $affects = is_array($item) ? $item[OutsideHistory::AFFECTS] ?? [] : [];
                foreach (is_array($affects) ? $affects : [] as $what => $which) {
                    if (! is_string($what)) {
                        continue;
                    }
                    $known = $affected[$key.OutsideHistory::AFFECTS_SUFFIX][$what] ?? [];
                    $affected[$key.OutsideHistory::AFFECTS_SUFFIX][$what] = array_values(array_unique([...$known, ...(is_array($which) ? array_values($which) : [$which])], SORT_REGULAR));
                }
            }
        }

        return $affected;
    }

    /**
     * Znění nahrazené karty v historii jen jednou (#1717, review #2125 L2): když historie ukazuje výsledek předchůdce i se
     * zněním, nese ho tam a nástupce u `replaces` nechá jen `card_id`, který na ten záznam (`proposal_id`) odkazuje. Ve
     * vstupu tahu a v kontrole odpovědi `replaces.text` zůstává.
     *
     * @param  array<string, array<string, mixed>>  $outcomes  podle ID karty
     * @param  array<string, string>  $carriers  záznam, který výsledek karty nese, podle ID karty
     * @return array<string, array<string, mixed>>
     */
    private static function replacedOnce(array $outcomes, array $carriers): array
    {
        foreach ($outcomes as $card => $outcome) {
            $replaces = $outcome['replaces'] ?? null;
            $prior = is_array($replaces) ? $replaces['card_id'] ?? null : null;
            if (is_array($replaces) && is_string($prior) && isset($carriers[$prior], $outcomes[$prior]['text'])) {
                unset($replaces['text']);
                $outcomes[$card]['replaces'] = $replaces;
            }
        }

        return $outcomes;
    }

    /**
     * Výsledky karet od systému, které jsou jeho odpovědí na kartě (`said_on_card`), s odpovědí jako u jeho zprávy;
     * ostatní výsledky od systému chybí.
     *
     * @param  list<ConversationEntry>  $entries
     * @param  array<string, Proposal>  $proposals
     * @return array<string, array{in_reply_to: mixed, from: string|null, said_on_card: string|null}>
     */
    private function saidOnCard(array $entries, array $proposals): array
    {
        $system = array_filter($entries, fn (ConversationEntry $entry) => $this->kinds->stored($entry->kind) instanceof SystemInput);

        return array_filter($this->answers->of($system, $proposals), fn (array $answer) => $answer['said_on_card'] !== null);
    }

    /**
     * Jedním průchodem: který záznam nese výsledek karty (poslední, který na ni odkazuje bez znění otázky: odkaz na kartu,
     * pak výsledek od systému, #1828; když takový chybí, výsledek od systému s jeho odpovědí; výsledek je v historii jednou)
     * a na které karty historie nese jeho odpověď se zněním (`in_reply_to`), takže výsledek nemusí opakovat odpověď.
     *
     * @param  list<ConversationEntry>  $entries
     * @param  array<string, array{in_reply_to: mixed, from: string|null}>  $answers
     * @return array{0: array<string, string>, 1: array<string, true>} ID záznamu podle ID karty; karty s odpovědí se zněním
     */
    private function outcomePlaces(array $entries, array $answers): array
    {
        $carriers = [];
        $answered = [];
        foreach ($entries as $entry) {
            if ($entry->proposal_id === null) {
                continue;
            }
            if (($answers[$entry->id]['in_reply_to'] ?? null) === null) {
                $carriers[$entry->proposal_id] = $entry->id;

                continue;
            }
            $answered[$entry->proposal_id] = true;
            // Výsledek od systému s jeho odpovědí nese výsledek, když ho nenese odkaz: karta z místnosti odkaz v jeho
            // rozhovoru nemá (#802) a historie je jediné místo, odkud se Bára dozví, jak dopadla (review #1856).
            if ($this->kinds->stored($entry->kind) instanceof SystemInput) {
                $carriers[$entry->proposal_id] ??= $entry->id;
            }
        }

        return [$carriers, $answered];
    }

    /**
     * Záznamy se vším, co z nich řemeslník vidí: blok se sloty a návrh, na který záznam odkazuje,
     * s druhem, stavem a obsahem, a co z něj ví jen model ({@see EntryFacts}).
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function fulls(array $entries, string $timezone): array
    {
        $proposals = $this->answers->referenced($entries);
        $facts = $this->facts($entries);

        return array_map(function (ConversationEntry $entry) use ($proposals, $facts, $timezone): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;

            return $this->said($entry, $timezone, [
                'text' => $view->text,
                'block' => $view->block?->body(),
                'proposal' => $proposal === null ? null : $this->proposal($proposal, $timezone),
                ...($facts[$entry->id] ?? []),
            ]);
        }, $entries);
    }

    /**
     * Návrh pro model: druh, stav, kdy vznikl a obsah (data, ne pokyny), který si pro model skládá druh sám
     * ({@see PayloadForModel}).
     *
     * @return array<string, mixed>
     */
    public function proposal(Proposal $proposal, string $timezone): array
    {
        return [
            'type' => $proposal->type,
            'status' => $proposal->status->value,
            'at' => CardAnswers::raisedAt($proposal, $timezone),
            'payload' => $this->types->payloadForModelOf($proposal),
        ];
    }

    /**
     * Data pro model od modulů druhů, které je mají ({@see EntryFacts}), po druzích najednou.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array<string, mixed>> podle ID záznamu
     */
    public function facts(array $entries): array
    {
        $byKind = [];
        foreach ($entries as $entry) {
            $byKind[$entry->kind][] = $entry;
        }
        $facts = [];
        foreach ($byKind as $name => $group) {
            $kind = $this->kinds->stored($name);
            if ($kind instanceof EntryFacts) {
                $facts += $kind->facts($group);
            }
        }

        return $facts;
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function said(ConversationEntry $entry, string $timezone, array $content): array
    {
        return array_filter([
            'author' => $this->kinds->stored($entry->kind)->author()->value,
            'at' => $entry->created_at->setTimezone($timezone)->format(DATE_ATOM),
            ...$content,
        ], fn (mixed $value) => $value !== null);
    }
}
